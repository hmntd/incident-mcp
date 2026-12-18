<?php

namespace App\Services\Triage;

use App\Jobs\SendIncidentNotificationJob;
use App\Jobs\TriageIncidentJob;
use App\Models\IncidentEpisode;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Support\Str;

class AnomalyIngestionService
{
    public function __construct(
        private readonly TriageRepository $repository,
        private readonly ?NotificationDispatcher $notifications = null,
    ) {}

    public function handleStreamMessage(array $fields): IncidentEpisode
    {
        $payload = [];
        if (isset($fields['payload']) && is_string($fields['payload'])) {
            $decoded = json_decode($fields['payload'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $serviceName = Str::limit((string) ($fields['service_name'] ?? $payload['service_name'] ?? 'unknown-service'), 128, '');
        $fingerprint = Str::limit((string) ($fields['fingerprint'] ?? $payload['fingerprint'] ?? 'unknown'), 64, '');
        $severity = Str::limit((string) ($fields['severity'] ?? $payload['severity'] ?? 'ERROR'), 16, '');
        $message = trim((string) ($payload['message'] ?? 'Anomalous telemetry detected'));
        $reportedCount = max(1, (int) ($payload['occurrence_count'] ?? 1));

        [$episode, $isNew] = $this->repository->upsertActiveEpisode(
            serviceName: $serviceName,
            fingerprint: $fingerprint,
            severity: $severity,
            message: $message,
            reportedCount: $reportedCount,
        );

        $queue = (string) config('triage.stream.queue', 'triage');
        $isEscalation = in_array($reportedCount, [50, 500], true);
        $shouldDispatch = $isNew || ($isEscalation && $episode->status !== IncidentEpisode::STATUS_TRIAGING);

        if ($shouldDispatch) {
            TriageIncidentJob::dispatch($episode->id)->onQueue($queue);
        }

        $dispatcher = $this->notifications ?? app(NotificationDispatcher::class);
        if ($isNew && $dispatcher->hasEnabledChannels()) {
            SendIncidentNotificationJob::dispatch(
                $dispatcher->buildEpisodeOpened($episode, $severity)->toArray(),
            )->onQueue($queue);
        }

        return $episode;
    }
}
