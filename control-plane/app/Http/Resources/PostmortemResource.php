<?php

namespace App\Http\Resources;

use App\Models\Postmortem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Postmortem
 */
class PostmortemResource extends JsonResource
{
    public static $wrap = 'postmortem';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'episode_id' => $this->resource->episode_id,
            'service_name' => $this->resource->service_name,
            'title' => $this->resource->title,
            'symptoms' => $this->resource->symptoms,
            'root_cause' => $this->resource->root_cause,
            'resolution' => $this->resource->resolution,
            'embedded' => $this->resource->embedding !== null,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
