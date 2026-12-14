<?php

namespace App\Services\Llm\Drivers;

use App\Services\Llm\Contracts\LlmDriver;
use App\Services\Llm\EmbeddingResponse;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\LlmResponse;
use Illuminate\Support\Facades\Http;

class AnthropicDriver implements LlmDriver
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly string $chatModel,
        private readonly int $timeout = 120,
    ) {}

    public function chat(string $systemPrompt, string $userPrompt, bool $jsonMode = true): LlmResponse
    {
        if (! is_string($this->apiKey) || trim($this->apiKey) === '') {
            throw new LlmProviderException('ANTHROPIC_API_KEY is not configured.');
        }

        $response = Http::timeout($this->timeout)
            ->withHeaders([
                'x-api-key' => $this->apiKey,
                'anthropic-version' => '2023-06-01',
            ])
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/messages', [
                'model' => $this->chatModel,
                'max_tokens' => 4096,
                'system' => $systemPrompt,
                'messages' => [
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            throw new LlmProviderException("Anthropic chat request failed ({$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $content = (string) data_get($data, 'content.0.text', '');
        if ($content === '') {
            throw new LlmProviderException('Anthropic returned an empty chat response.');
        }

        $promptTokens = (int) data_get($data, 'usage.input_tokens', 0);
        $completionTokens = (int) data_get($data, 'usage.output_tokens', 0);

        return new LlmResponse(
            content: $content,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $promptTokens + $completionTokens,
            model: $this->chatModel,
            driver: 'anthropic',
        );
    }

    public function embed(string $text): EmbeddingResponse
    {
        throw new LlmProviderException(
            'Anthropic does not provide an embedding API; configure LLM_EMBED_DRIVER=ollama|openai|gemini.'
        );
    }
}
