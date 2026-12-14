<?php

namespace App\Services\Llm\Drivers;

use App\Services\Llm\Contracts\LlmDriver;
use App\Services\Llm\EmbeddingResponse;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\LlmResponse;
use Illuminate\Support\Facades\Http;

class OllamaDriver implements LlmDriver
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $chatModel,
        private readonly string $embedModel,
        private readonly int $timeout = 120,
    ) {}

    public function chat(string $systemPrompt, string $userPrompt, bool $jsonMode = true): LlmResponse
    {
        $payload = [
            'model' => $this->chatModel,
            'stream' => false,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        if ($jsonMode) {
            $payload['format'] = 'json';
        }

        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/api/chat', $payload);

        if ($response->failed()) {
            throw new LlmProviderException("Ollama chat request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $content = (string) data_get($data, 'message.content', '');
        if ($content === '') {
            throw new LlmProviderException('Ollama returned an empty chat response.');
        }

        $promptTokens = (int) data_get($data, 'prompt_eval_count', 0);
        $completionTokens = (int) data_get($data, 'eval_count', 0);

        return new LlmResponse(
            content: $content,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $promptTokens + $completionTokens,
            model: $this->chatModel,
            driver: 'ollama',
        );
    }

    public function embed(string $text): EmbeddingResponse
    {
        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/api/embed', [
                'model' => $this->embedModel,
                'input' => $text,
            ]);

        if ($response->failed()) {
            throw new LlmProviderException("Ollama embed request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $vector = data_get($data, 'embeddings.0');

        if (! is_array($vector) || $vector === []) {
            throw new LlmProviderException('Ollama returned an empty embedding vector.');
        }

        return new EmbeddingResponse(
            vector: array_map(static fn (mixed $v): float => (float) $v, $vector),
            tokens: (int) data_get($data, 'prompt_eval_count', 0),
            model: $this->embedModel,
            driver: 'ollama',
        );
    }
}
