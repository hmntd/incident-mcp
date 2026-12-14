<?php

namespace App\Services\Llm;

readonly class EmbeddingResponse
{
    /**
     * @param  array<int, float>  $vector
     */
    public function __construct(
        public array $vector,
        public int $tokens,
        public string $model,
        public string $driver,
    ) {}
}
