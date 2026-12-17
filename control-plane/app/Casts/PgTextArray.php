<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Casts between PHP string arrays and PostgreSQL TEXT[] literals (or JSON on non-pgsql drivers).
 */
class PgTextArray implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return array_values(array_map(static fn (mixed $v): string => (string) $v, $value));
        }

        $raw = trim((string) $value);
        if ($raw === '' || $raw === '{}') {
            return [];
        }

        if (str_starts_with($raw, '[')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
        }

        if (str_starts_with($raw, '{') && str_ends_with($raw, '}')) {
            return $this->parsePgArrayLiteral(substr($raw, 1, -1));
        }

        return [$raw];
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $items = array_values(array_map(static fn (mixed $v): string => (string) $v, (array) $value));

        $connectionName = $model->getConnectionName() ?: (string) config('database.default');
        $driver = config("database.connections.{$connectionName}.driver");

        if ($driver !== 'pgsql') {
            return json_encode($items, JSON_THROW_ON_ERROR);
        }

        $escaped = array_map(
            static fn (string $item): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $item).'"',
            $items,
        );

        return '{'.implode(',', $escaped).'}';
    }

    private function parsePgArrayLiteral(string $inner): array
    {
        if ($inner === '') {
            return [];
        }

        $items = [];
        $current = '';
        $inQuotes = false;
        $escaped = false;
        $length = strlen($inner);

        for ($i = 0; $i < $length; $i++) {
            $ch = $inner[$i];

            if ($escaped) {
                $current .= $ch;
                $escaped = false;

                continue;
            }

            if ($ch === '\\') {
                $escaped = true;

                continue;
            }

            if ($ch === '"') {
                $inQuotes = ! $inQuotes;

                continue;
            }

            if ($ch === ',' && ! $inQuotes) {
                $items[] = $current;
                $current = '';

                continue;
            }

            $current .= $ch;
        }

        $items[] = $current;

        return $items;
    }
}
