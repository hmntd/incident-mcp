<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StatsResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'total_episodes' => (int) ($this->resource['total_episodes'] ?? 0),
            'open_count' => (int) ($this->resource['open_count'] ?? 0),
            'triaging_count' => (int) ($this->resource['triaging_count'] ?? 0),
            'mitigated_count' => (int) ($this->resource['mitigated_count'] ?? 0),
            'resolved_count' => (int) ($this->resource['resolved_count'] ?? 0),
            'total_occurrences' => (int) ($this->resource['total_occurrences'] ?? 0),
            'total_tokens_consumed' => (int) ($this->resource['total_tokens_consumed'] ?? 0),
            'verified_mitigations' => (int) ($this->resource['verified_mitigations'] ?? 0),
            'services' => array_values((array) ($this->resource['services'] ?? [])),
            'episode_token_budget' => (int) ($this->resource['episode_token_budget'] ?? 15000),
            'daily_token_budget' => (int) ($this->resource['daily_token_budget'] ?? 250000),
            'llm_driver' => $this->resource['llm_driver'] ?? null,
            'llm_configured' => (bool) ($this->resource['llm_configured'] ?? false),
            'notification_channels' => array_values((array) ($this->resource['notification_channels'] ?? [])),
        ];
    }
}
