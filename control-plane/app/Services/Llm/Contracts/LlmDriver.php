<?php

namespace App\Services\Llm\Contracts;

use App\Services\Llm\EmbeddingResponse;
use App\Services\Llm\LlmResponse;

interface LlmDriver
{
    public function chat(string $systemPrompt, string $userPrompt, bool $jsonMode = true): LlmResponse;

    public function embed(string $text): EmbeddingResponse;
}
