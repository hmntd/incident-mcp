<?php

namespace App\Http\Controllers\Episodes;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResolveEpisodeRequest;
use App\Http\Resources\EpisodeResource;
use App\Models\IncidentEpisode;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ResolveEpisodeController extends Controller
{
    public function __invoke(
        string $id,
        ResolveEpisodeRequest $request,
        TriageRepository $repository,
    ): JsonResponse {
        $episode = $repository->findEpisode($id);
        if ($episode === null) {
            return response()->json(['error' => 'Episode not found.'], HttpResponse::HTTP_NOT_FOUND);
        }

        $validated = $request->validated();

        $episode->status = IncidentEpisode::STATUS_RESOLVED;
        if (array_key_exists('mitigation_pr_url', $validated)) {
            $episode->mitigation_pr_url = $validated['mitigation_pr_url'];
        }
        $repository->saveEpisode($episode);

        return (new EpisodeResource($episode))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }
}
