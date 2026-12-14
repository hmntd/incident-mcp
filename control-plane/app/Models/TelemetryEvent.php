<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Read-only model backed by the TimescaleDB telemetry_events hypertable.
 */
class TelemetryEvent extends Model
{
    protected $table = 'telemetry_events';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'time' => 'datetime',
            'duration_ms' => 'float',
            'attributes' => 'array',
        ];
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('TelemetryEvent is read-only.');
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new LogicException('TelemetryEvent is read-only.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('TelemetryEvent is read-only.');
    }
}
