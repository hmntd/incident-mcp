<?php

namespace App\Http\Resources;

use App\Models\IncidentEpisode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin IncidentEpisode
 */
class EpisodeResource extends JsonResource
{
    public static $wrap = 'episode';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $report = $this->resource->decodedReport();

        return [
            'id' => $this->resource->id,
            'service_name' => $this->resource->service_name,
            'fingerprint' => $this->resource->fingerprint,
            'status' => $this->resource->status,
            'title' => $this->resource->title,
            'occurrence_count' => (int) $this->resource->occurrence_count,
            'first_seen_at' => $this->resource->first_seen_at?->toIso8601String(),
            'last_seen_at' => $this->resource->last_seen_at?->toIso8601String(),
            'suspected_commit' => $this->resource->suspected_commit,
            'mitigation_pr_url' => $this->resource->mitigation_pr_url,
            'tokens_consumed' => (int) $this->resource->tokens_consumed,
            'has_report' => $report !== null,
            'patch_verified' => (bool) data_get($report, 'verification.verified', false),
        ];
    }
}
