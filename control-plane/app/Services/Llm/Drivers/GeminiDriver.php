<?php

namespace App\Services\Llm\Drivers;

use App\Services\Llm\Contracts\LlmDriver;
use App\Services\Llm\EmbeddingResponse;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\LlmResponse;
use Illuminate\Support\Facades\Http;

class GeminiDriver implements LlmDriver
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly string $chatModel,
        private readonly string $embedModel,
        private readonly int $dimensions = 768,
        private readonly int $timeout = 120,
    ) {}

    public function chat(string $systemPrompt, string $userPrompt, bool $jsonMode = true): LlmResponse
    {
        $apiKey = $this->requireApiKey();

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $userPrompt]],
                ],
            ],
        ];

        if ($jsonMode) {
            $payload['generationConfig'] = [
                'responseMimeType' => 'application/json',
            ];
        }

        $url = rtrim($this->baseUrl, '/')."/models/{$this->chatModel}:generateContent";

        $response = Http::timeout($this->timeout)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->acceptJson()
            ->post($url, $payload);

        if ($response->failed()) {
            throw new LlmProviderException("Gemini chat request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $content = (string) data_get($data, 'candidates.0.content.parts.0.text', '');
        if ($content === '') {
            throw new LlmProviderException('Gemini returned an empty chat response.');
        }

        $promptTokens = (int) data_get($data, 'usageMetadata.promptTokenCount', 0);
        $completionTokens = (int) data_get($data, 'usageMetadata.candidatesTokenCount', 0);
        $totalTokens = (int) data_get($data, 'usageMetadata.totalTokenCount', $promptTokens + $completionTokens);

        return new LlmResponse(
            content: $content,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $totalTokens,
            model: $this->chatModel,
            driver: 'gemini',
        );
    }

    public function embed(string $text): EmbeddingResponse
    {
        $apiKey = $this->requireApiKey();

        $url = rtrim($this->baseUrl, '/')."/models/{$this->embedModel}:embedContent";

        $response = Http::timeout($this->timeout)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->acceptJson()
            ->post($url, [
                'model' => "models/{$this->embedModel}",
                'content' => [
                    'parts' => [['text' => $text]],
                ],
                'outputDimensionality' => $this->dimensions,
            ]);

        if ($response->failed()) {
            throw new LlmProviderException("Gemini embed request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $vector = data_get($data, 'embedding.values');

        if (! is_array($vector) || $vector === []) {
            throw new LlmProviderException('Gemini returned an empty embedding vector.');
        }

        return new EmbeddingResponse(
            vector: array_map(static fn (mixed $v): float => (float) $v, $vector),
            tokens: 0,
            model: $this->embedModel,
            driver: 'gemini',
        );
    }

    private function requireApiKey(): string
    {
        if (! is_string($this->apiKey) || trim($this->apiKey) === '') {
            throw new LlmProviderException('GEMINI_API_KEY is not configured.');
        }

        return $this->apiKey;
    }
}
