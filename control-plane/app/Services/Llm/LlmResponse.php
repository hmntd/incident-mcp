<?php

namespace App\Services\Llm;

readonly class LlmResponse
{
    public function __construct(
        public string $content,
        public int $promptTokens,
        public int $completionTokens,
        public int $totalTokens,
        public string $model,
        public string $driver,
    ) {}
}
