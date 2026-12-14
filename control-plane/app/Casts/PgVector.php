<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Casts between PHP float arrays and pgvector's "[x,y,...]" string representation.
 */
class PgVector implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $v): float => (float) $v, array_values($value));
        }

        $trimmed = trim((string) $value, "[] \t\n\r\0\x0B");
        if ($trimmed === '') {
            return [];
        }

        return array_map(
            static fn (string $item): float => (float) trim($item),
            explode(',', $trimmed),
        );
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        $formatted = array_map(
            static fn (mixed $v): string => (string) (float) $v,
            array_values((array) $value),
        );

        return '['.implode(',', $formatted).']';
    }
}
