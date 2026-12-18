<?php

namespace App\Http\Controllers\Episodes;

use App\Http\Controllers\Controller;
use App\Http\Requests\RetriageEpisodeRequest;
use App\Http\Resources\RetriageEpisodeResource;
use App\Jobs\TriageIncidentJob;
use App\Models\IncidentEpisode;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class RetriageEpisodeController extends Controller
{
    public function __invoke(
        string $id,
        RetriageEpisodeRequest $request,
        TriageRepository $repository,
        LlmClient $llm,
    ): JsonResponse {
        $episode = $repository->findEpisode($id);
        if ($episode === null) {
            return response()->json(['error' => 'Episode not found.'], HttpResponse::HTTP_NOT_FOUND);
        }

        if (! $llm->isConfigured()) {
            return response()->json(
                ['error' => 'No LLM driver configured. Connect an LLM before running triage.'],
                HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($episode->status === IncidentEpisode::STATUS_RESOLVED) {
            return response()->json(
                ['error' => 'Cannot run triage on a resolved episode.'],
                HttpResponse::HTTP_CONFLICT,
            );
        }

        if ($episode->status === IncidentEpisode::STATUS_TRIAGING) {
            return response()->json(
                ['error' => 'Triage is already in progress for this episode.'],
                HttpResponse::HTTP_CONFLICT,
            );
        }

        $episode->status = IncidentEpisode::STATUS_TRIAGING;
        $repository->saveEpisode($episode);

        TriageIncidentJob::dispatch($episode->id);

        return (new RetriageEpisodeResource($episode, $llm->configuredDriver()))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_ACCEPTED);
    }
}
