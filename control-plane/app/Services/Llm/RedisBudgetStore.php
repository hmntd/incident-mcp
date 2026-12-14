<?php

namespace App\Services\Llm;

use App\Services\Llm\Contracts\BudgetStore;
use Illuminate\Support\Facades\Redis;

class RedisBudgetStore implements BudgetStore
{
    public function get(string $key): int
    {
        $redis = Redis::connection((string) config('triage.stream.connection', 'streams'));
        $value = $redis->get($key);

        return $value === false || $value === null ? 0 : (int) $value;
    }

    public function increment(string $key, int $amount, int $ttlSeconds): int
    {
        $redis = Redis::connection((string) config('triage.stream.connection', 'streams'));
        $updated = (int) $redis->incrBy($key, $amount);

        if ((int) $redis->ttl($key) < 0) {
            $redis->expire($key, $ttlSeconds);
        }

        return $updated;
    }
}
