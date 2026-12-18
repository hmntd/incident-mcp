<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\Contracts\NotificationChannel;
use App\Services\Notifications\IncidentNotification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SlackChannel implements NotificationChannel
{
    public function __construct(
        private readonly ?string $webhookUrl,
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function name(): string
    {
        return 'slack';
    }

    public function isEnabled(): bool
    {
        return is_string($this->webhookUrl) && trim($this->webhookUrl) !== '';
    }

    public function send(IncidentNotification $notification): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $commitText = $notification->suspectedCommit
            ? substr($notification->suspectedCommit, 0, 12)
            : 'none';

        $fields = [
            ['type' => 'mrkdwn', 'text' => "*Service:*\n`{$notification->serviceName}`"],
            ['type' => 'mrkdwn', 'text' => "*Status:*\n`{$notification->status}`"],
            ['type' => 'mrkdwn', 'text' => "*Occurrences:*\n{$notification->occurrenceCount}"],
            ['type' => 'mrkdwn', 'text' => "*Suspect Commit:*\n`{$commitText}`"],
        ];

        $bodyText = $notification->summary ?: $notification->title;

        $payload = [
            'text' => "{$notification->headline()} — {$notification->title}",
            'blocks' => [
                [
                    'type' => 'header',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => $notification->headline(),
                    ],
                ],
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => "*{$notification->title}*\n{$bodyText}",
                    ],
                ],
                [
                    'type' => 'section',
                    'fields' => $fields,
                ],
                [
                    'type' => 'actions',
                    'elements' => [
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Open Incident'],
                            'url' => $notification->episodeUrl,
                        ],
                    ],
                ],
            ],
        ];

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->post((string) $this->webhookUrl, $payload);

        if ($response->failed()) {
            throw new RuntimeException("Slack webhook failed ({$response->status()}): {$response->body()}");
        }
    }
}
