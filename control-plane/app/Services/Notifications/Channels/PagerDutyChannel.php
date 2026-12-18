<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\Contracts\NotificationChannel;
use App\Services\Notifications\IncidentNotification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PagerDutyChannel implements NotificationChannel
{
    public function __construct(
        private readonly ?string $routingKey,
        private readonly string $eventsUrl = 'https://events.pagerduty.com/v2/enqueue',
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function name(): string
    {
        return 'pagerduty';
    }

    public function isEnabled(): bool
    {
        return is_string($this->routingKey) && trim($this->routingKey) !== '';
    }

    public function send(IncidentNotification $notification): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $pdSeverity = match (strtoupper($notification->severity)) {
            'FATAL', 'CRITICAL' => 'critical',
            'LATENCY_BREACH' => 'warning',
            default => $notification->isPatchVerified() ? 'info' : 'error',
        };

        $payload = [
            'routing_key' => (string) $this->routingKey,
            'event_action' => 'trigger',
            'dedup_key' => "incident-mcp:{$notification->episodeId}:{$notification->eventType}",
            'payload' => [
                'summary' => "{$notification->headline()} — {$notification->title}",
                'source' => $notification->serviceName,
                'severity' => $pdSeverity,
                'component' => $notification->serviceName,
                'custom_details' => [
                    'episode_id' => $notification->episodeId,
                    'status' => $notification->status,
                    'occurrence_count' => $notification->occurrenceCount,
                    'fingerprint' => $notification->fingerprint,
                    'suspected_commit' => $notification->suspectedCommit,
                    'patch_verified' => $notification->patchVerified,
                    'summary' => $notification->summary,
                ],
            ],
            'links' => [
                [
                    'href' => $notification->episodeUrl,
                    'text' => 'Open in incident-mcp',
                ],
            ],
        ];

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->post($this->eventsUrl, $payload);

        if ($response->failed()) {
            throw new RuntimeException("PagerDuty Events API failed ({$response->status()}): {$response->body()}");
        }
    }
}
