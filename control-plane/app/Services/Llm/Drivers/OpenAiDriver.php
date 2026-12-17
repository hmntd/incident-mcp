<?php

namespace App\Services\Llm\Drivers;

use App\Services\Llm\Contracts\LlmDriver;
use App\Services\Llm\EmbeddingResponse;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\LlmResponse;
use Illuminate\Support\Facades\Http;

class OpenAiDriver implements LlmDriver
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly string $chatModel,
        private readonly string $embedModel,
        private readonly int $dimensions = 768,
        private readonly int $timeout = 120,
        private readonly string $driverName = 'openai',
        private readonly ?string $embedBaseUrl = null,
    ) {}

    public function chat(string $systemPrompt, string $userPrompt, bool $jsonMode = true): LlmResponse
    {
        $apiKey = $this->requireApiKey();
        $label = ucfirst($this->driverName);

        $payload = [
            'model' => $this->chatModel,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::timeout($this->timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/chat/completions', $payload);

        if ($response->failed()) {
            throw new LlmProviderException("{$label} chat request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $content = (string) data_get($data, 'choices.0.message.content', '');
        if ($content === '') {
            throw new LlmProviderException("{$label} returned an empty chat response.");
        }

        $promptTokens = (int) data_get($data, 'usage.prompt_tokens', 0);
        $completionTokens = (int) data_get($data, 'usage.completion_tokens', 0);
        $totalTokens = (int) data_get($data, 'usage.total_tokens', $promptTokens + $completionTokens);

        return new LlmResponse(
            content: $content,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $totalTokens,
            model: $this->chatModel,
            driver: $this->driverName,
        );
    }

    public function embed(string $text): EmbeddingResponse
    {
        $apiKey = $this->requireApiKey();
        $label = ucfirst($this->driverName);
        $endpointBase = is_string($this->embedBaseUrl) && trim($this->embedBaseUrl) !== ''
            ? $this->embedBaseUrl
            : $this->baseUrl;

        $response = Http::timeout($this->timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post(rtrim($endpointBase, '/').'/embeddings', [
                'model' => $this->embedModel,
                'input' => $text,
                'dimensions' => $this->dimensions,
            ]);

        if ($response->failed()) {
            throw new LlmProviderException("{$label} embed request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $vector = data_get($data, 'data.0.embedding');

        if (! is_array($vector) || $vector === []) {
            throw new LlmProviderException("{$label} returned an empty embedding vector.");
        }

        $tokens = (int) data_get($data, 'usage.total_tokens', data_get($data, 'usage.prompt_tokens', 0));

        return new EmbeddingResponse(
            vector: array_map(static fn (mixed $v): float => (float) $v, $vector),
            tokens: $tokens,
            model: $this->embedModel,
            driver: $this->driverName,
        );
    }

    private function requireApiKey(): string
    {
        if (! is_string($this->apiKey) || trim($this->apiKey) === '') {
            $envKey = strtoupper($this->driverName).'_API_KEY';
            throw new LlmProviderException("{$envKey} is not configured.");
        }

        return $this->apiKey;
    }
}
