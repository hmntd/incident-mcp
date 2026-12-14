<?php

namespace Tests\Support;

use App\Services\Llm\Contracts\BudgetStore;

class InMemoryBudgetStore implements BudgetStore
{
    /**
     * @var array<string, int>
     */
    public array $values = [];

    /**
     * @var array<string, int>
     */
    public array $ttls = [];

    public function get(string $key): int
    {
        return $this->values[$key] ?? 0;
    }

    public function increment(string $key, int $amount, int $ttlSeconds): int
    {
        $this->values[$key] = ($this->values[$key] ?? 0) + $amount;
        $this->ttls[$key] = $ttlSeconds;

        return $this->values[$key];
    }
}
