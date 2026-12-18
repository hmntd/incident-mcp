<?php

namespace App\Http\Resources;

use App\Models\IncidentEpisode;
use App\Models\Postmortem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ResolveEpisodeResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        private readonly IncidentEpisode $episode,
        private readonly ?Postmortem $postmortem = null,
        private readonly bool $postmortemEmbedded = false,
        private readonly ?string $embeddingWarning = null,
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
            'postmortem' => $this->postmortem !== null
                ? (new PostmortemResource($this->postmortem))->resolve($request)
                : null,
            'postmortem_embedded' => $this->postmortemEmbedded,
            'embedding_warning' => $this->embeddingWarning,
        ];
    }
}
