<?php

namespace App\Http\Controllers\Episodes;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListEpisodesRequest;
use App\Http\Resources\EpisodeCollection;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ListEpisodesController extends Controller
{
    public function __invoke(ListEpisodesRequest $request, TriageRepository $repository): JsonResponse
    {
        $episodes = $repository->listEpisodes(
            status: $request->statusFilter(),
            serviceName: $request->serviceNameFilter(),
            limit: $request->limitValue(),
        );

        return (new EpisodeCollection($episodes))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }
}
