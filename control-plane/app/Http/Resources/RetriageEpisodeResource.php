<?php

namespace App\Http\Resources;

use App\Models\IncidentEpisode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RetriageEpisodeResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        private readonly IncidentEpisode $episode,
        private readonly ?string $llmDriver = null,
    ) {
        parent::__construct($episode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'episode' => (new EpisodeResource($this->episode))->resolve($request),
            'queued' => true,
            'llm_driver' => $this->llmDriver,
        ];
    }
}
