<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\Contracts\NotificationChannel;
use App\Services\Notifications\IncidentNotification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DiscordChannel implements NotificationChannel
{
    private const COLOR_EPISODE_OPENED = 15680580; // #EF4444

    private const COLOR_PATCH_VERIFIED = 1096065; // #10B981

    public function __construct(
        private readonly ?string $webhookUrl,
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function name(): string
    {
        return 'discord';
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
            'content' => $notification->headline(),
            'embeds' => [[
                'title' => $notification->title,
                'url' => $notification->episodeUrl,
                'description' => $notification->summary ?: 'Autonomous incident notification from incident-mcp.',
                'color' => $notification->isPatchVerified()
                    ? self::COLOR_PATCH_VERIFIED
                    : self::COLOR_EPISODE_OPENED,
                'fields' => [
                    ['name' => 'Service', 'value' => "`{$notification->serviceName}`", 'inline' => true],
                    ['name' => 'Status', 'value' => "`{$notification->status}`", 'inline' => true],
                    ['name' => 'Occurrences', 'value' => (string) $notification->occurrenceCount, 'inline' => true],
                    ['name' => 'Suspect Commit', 'value' => "`{$commitText}`", 'inline' => true],
                ],
            ]],
        ];

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->post((string) $this->webhookUrl, $payload);

        if ($response->failed()) {
            throw new RuntimeException("Discord webhook failed ({$response->status()}): {$response->body()}");
        }
    }
}
