<?php

namespace App\Http\Controllers\Stats;

use App\Http\Controllers\Controller;
use App\Http\Resources\StatsResource;
use App\Services\Llm\LlmClient;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ShowStatsController extends Controller
{
    public function __invoke(
        TriageRepository $repository,
        LlmClient $llm,
        NotificationDispatcher $notifications,
    ): JsonResponse {
        $stats = array_merge($repository->episodeStats(), [
            'episode_token_budget' => (int) config('triage.budgets.episode_max_tokens', 15000),
            'daily_token_budget' => (int) config('triage.budgets.daily_max_tokens', 250000),
            'llm_driver' => $llm->configuredDriver(),
            'llm_configured' => $llm->isConfigured(),
            'notification_channels' => $notifications->enabledChannelNames(),
        ]);

        return (new StatsResource($stats))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }
}
