<?php

namespace App\Http\Resources;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\Postmortem;
use App\Models\TelemetryEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class EpisodeDetailResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  Collection<int, TelemetryEvent>  $telemetry
     */
    public function __construct(
        private readonly IncidentEpisode $episode,
        private readonly ?CommitDiff $commitDiff,
        private readonly Collection $telemetry,
        private readonly ?Postmortem $savedPostmortem = null,
    ) {
        parent::__construct($episode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'episode' => array_merge(
                (new EpisodeResource($this->episode))->resolve($request),
                [
                    'report' => $this->episode->decodedReport(),
                    'raw_root_cause_report' => $this->episode->root_cause_report,
                ],
            ),
            'suspected_commit_diff' => $this->commitDiff !== null
                ? (new CommitDiffResource($this->commitDiff))->resolve($request)
                : null,
            'telemetry' => TelemetryEventResource::collection($this->telemetry)->resolve($request),
            'saved_postmortem' => $this->savedPostmortem !== null
                ? (new PostmortemResource($this->savedPostmortem))->resolve($request)
                : null,
        ];
    }
}
