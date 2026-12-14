<?php

namespace App\Services\Llm\Contracts;

interface BudgetStore
{
    public function get(string $key): int;

    public function increment(string $key, int $amount, int $ttlSeconds): int;
}
