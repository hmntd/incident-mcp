<?php

namespace App\Services\Notifications;

class IncidentNotification
{
    public const EVENT_EPISODE_OPENED = 'episode.opened';

    public const EVENT_PATCH_VERIFIED = 'patch.verified';

    public function __construct(
        public readonly string $eventType,
        public readonly string $episodeId,
        public readonly string $serviceName,
        public readonly string $title,
        public readonly string $severity,
        public readonly string $status,
        public readonly int $occurrenceCount,
        public readonly string $fingerprint,
        public readonly ?string $summary,
        public readonly ?string $suspectedCommit,
        public readonly string $episodeUrl,
        public readonly bool $patchVerified,
    ) {}

    public function isPatchVerified(): bool
    {
        return $this->eventType === self::EVENT_PATCH_VERIFIED;
    }

    public function headline(): string
    {
        return $this->isPatchVerified()
            ? "[incident-mcp] Verified Patch Ready · {$this->serviceName}"
            : "[incident-mcp] {$this->severity} Episode Opened · {$this->serviceName}";
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_type' => $this->eventType,
            'episode_id' => $this->episodeId,
            'service_name' => $this->serviceName,
            'title' => $this->title,
            'severity' => $this->severity,
            'status' => $this->status,
            'occurrence_count' => $this->occurrenceCount,
            'fingerprint' => $this->fingerprint,
            'summary' => $this->summary,
            'suspected_commit' => $this->suspectedCommit,
            'episode_url' => $this->episodeUrl,
            'patch_verified' => $this->patchVerified,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            eventType: (string) ($data['event_type'] ?? self::EVENT_EPISODE_OPENED),
            episodeId: (string) ($data['episode_id'] ?? ''),
            serviceName: (string) ($data['service_name'] ?? 'unknown-service'),
            title: (string) ($data['title'] ?? ''),
            severity: (string) ($data['severity'] ?? 'ERROR'),
            status: (string) ($data['status'] ?? 'open'),
            occurrenceCount: (int) ($data['occurrence_count'] ?? 1),
            fingerprint: (string) ($data['fingerprint'] ?? ''),
            summary: isset($data['summary']) && is_string($data['summary']) ? $data['summary'] : null,
            suspectedCommit: isset($data['suspected_commit']) && is_string($data['suspected_commit']) ? $data['suspected_commit'] : null,
            episodeUrl: (string) ($data['episode_url'] ?? ''),
            patchVerified: (bool) ($data['patch_verified'] ?? false),
        );
    }
}
