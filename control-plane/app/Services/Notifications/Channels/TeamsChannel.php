<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\Contracts\NotificationChannel;
use App\Services\Notifications\IncidentNotification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TeamsChannel implements NotificationChannel
{
    public function __construct(
        private readonly ?string $webhookUrl,
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function name(): string
    {
        return 'teams';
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

        $payload = [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [
                        [
                            'type' => 'TextBlock',
                            'size' => 'Medium',
                            'weight' => 'Bolder',
                            'text' => $notification->headline(),
                            'color' => $notification->isPatchVerified() ? 'Good' : 'Attention',
                        ],
                        [
                            'type' => 'TextBlock',
                            'wrap' => true,
                            'text' => $notification->summary ?: $notification->title,
                        ],
                        [
                            'type' => 'FactSet',
                            'facts' => [
                                ['title' => 'Service', 'value' => $notification->serviceName],
                                ['title' => 'Status', 'value' => $notification->status],
                                ['title' => 'Occurrences', 'value' => (string) $notification->occurrenceCount],
                                ['title' => 'Suspect Commit', 'value' => $commitText],
                            ],
                        ],
                    ],
                    'actions' => [
                        [
                            'type' => 'Action.OpenUrl',
                            'title' => 'Inspect Episode',
                            'url' => $notification->episodeUrl,
                        ],
                    ],
                ],
            ]],
        ];

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->post((string) $this->webhookUrl, $payload);

        if ($response->failed()) {
            throw new RuntimeException("Microsoft Teams webhook failed ({$response->status()}): {$response->body()}");
        }
    }
}
