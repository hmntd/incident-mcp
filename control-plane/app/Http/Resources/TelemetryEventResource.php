<?php

namespace App\Http\Resources;

use App\Models\TelemetryEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TelemetryEvent
 */
class TelemetryEventResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'time' => $this->resource->time?->toIso8601String(),
            'trace_id' => $this->resource->trace_id,
            'span_id' => $this->resource->span_id,
            'service_name' => $this->resource->service_name,
            'severity' => $this->resource->severity,
            'fingerprint' => $this->resource->fingerprint,
            'message' => $this->resource->message,
            'stack_trace' => $this->resource->stack_trace,
            'duration_ms' => $this->resource->duration_ms,
            'attributes' => $this->resource->attributes ?? [],
        ];
    }
}
