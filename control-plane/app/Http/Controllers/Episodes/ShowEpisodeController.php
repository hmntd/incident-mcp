<?php

namespace App\Http\Controllers\Episodes;

use App\Http\Controllers\Controller;
use App\Http\Resources\EpisodeDetailResource;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ShowEpisodeController extends Controller
{
    public function __invoke(string $id, TriageRepository $repository): JsonResponse
    {
        $episode = $repository->findEpisode($id);
        if ($episode === null) {
            return response()->json(['error' => 'Episode not found.'], HttpResponse::HTTP_NOT_FOUND);
        }

        $commitDiff = is_string($episode->suspected_commit) && $episode->suspected_commit !== ''
            ? $repository->findCommitDiff($episode->suspected_commit)
            : null;
        $telemetry = $repository->recentTelemetryForEpisode(
            $episode->service_name,
            $episode->fingerprint,
            25,
        );
        $savedPostmortem = $repository->findPostmortemForEpisode($episode->id);

        return (new EpisodeDetailResource($episode, $commitDiff, $telemetry, $savedPostmortem))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }
}
