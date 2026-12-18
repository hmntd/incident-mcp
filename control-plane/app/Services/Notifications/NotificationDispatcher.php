<?php

namespace App\Services\Notifications;

use App\Models\IncidentEpisode;
use App\Services\Notifications\Channels\DiscordChannel;
use App\Services\Notifications\Channels\PagerDutyChannel;
use App\Services\Notifications\Channels\SlackChannel;
use App\Services\Notifications\Channels\TeamsChannel;
use App\Services\Notifications\Contracts\NotificationChannel;
use Illuminate\Support\Facades\Log;
use Throwable;

class NotificationDispatcher
{
    /**
     * @var array<int, NotificationChannel>
     */
    private readonly array $channels;

    /**
     * @param  array<int, NotificationChannel>|null  $channels
     */
    public function __construct(?array $channels = null)
    {
        if ($channels !== null) {
            $this->channels = $channels;

            return;
        }

        $timeout = (int) config('triage.notifications.timeout', 10);

        $this->channels = [
            new SlackChannel(
                webhookUrl: $this->nullableString(config('triage.notifications.slack_webhook_url')),
                timeoutSeconds: $timeout,
            ),
            new DiscordChannel(
                webhookUrl: $this->nullableString(config('triage.notifications.discord_webhook_url')),
                timeoutSeconds: $timeout,
            ),
            new TeamsChannel(
                webhookUrl: $this->nullableString(config('triage.notifications.teams_webhook_url')),
                timeoutSeconds: $timeout,
            ),
            new PagerDutyChannel(
                routingKey: $this->nullableString(config('triage.notifications.pagerduty_routing_key')),
                eventsUrl: (string) config('triage.notifications.pagerduty_events_url', 'https://events.pagerduty.com/v2/enqueue'),
                timeoutSeconds: $timeout,
            ),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function enabledChannelNames(): array
    {
        $names = [];
        foreach ($this->channels as $channel) {
            if ($channel->isEnabled()) {
                $names[] = $channel->name();
            }
        }

        return $names;
    }

    public function hasEnabledChannels(): bool
    {
        return $this->enabledChannelNames() !== [];
    }

    /**
     * @return array{sent: array<int, string>, failed: array<string, string>}
     */
    public function send(IncidentNotification $notification): array
    {
        $sent = [];
        $failed = [];

        foreach ($this->channels as $channel) {
            if (! $channel->isEnabled()) {
                continue;
            }

            try {
                $channel->send($notification);
                $sent[] = $channel->name();
            } catch (Throwable $e) {
                $failed[$channel->name()] = $e->getMessage();
                Log::warning('Failed to deliver incident notification.', [
                    'channel' => $channel->name(),
                    'episode_id' => $notification->episodeId,
                    'event_type' => $notification->eventType,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    public function buildEpisodeOpened(IncidentEpisode $episode, string $severity): IncidentNotification
    {
        return new IncidentNotification(
            eventType: IncidentNotification::EVENT_EPISODE_OPENED,
            episodeId: (string) $episode->id,
            serviceName: $episode->service_name,
            title: $episode->title,
            severity: $severity,
            status: $episode->status,
            occurrenceCount: (int) $episode->occurrence_count,
            fingerprint: $episode->fingerprint,
            summary: null,
            suspectedCommit: $episode->suspected_commit,
            episodeUrl: $this->episodeUrl((string) $episode->id),
            patchVerified: false,
        );
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function buildPatchVerified(IncidentEpisode $episode, array $report): IncidentNotification
    {
        return new IncidentNotification(
            eventType: IncidentNotification::EVENT_PATCH_VERIFIED,
            episodeId: (string) $episode->id,
            serviceName: $episode->service_name,
            title: $episode->title,
            severity: 'INFO',
            status: $episode->status,
            occurrenceCount: (int) $episode->occurrence_count,
            fingerprint: $episode->fingerprint,
            summary: isset($report['summary']) && is_string($report['summary']) ? $report['summary'] : null,
            suspectedCommit: $episode->suspected_commit,
            episodeUrl: $this->episodeUrl((string) $episode->id),
            patchVerified: true,
        );
    }

    private function episodeUrl(string $episodeId): string
    {
        $base = rtrim((string) config('app.url', 'http://127.0.0.1:8000'), '/');

        return "{$base}/episodes/{$episodeId}";
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
