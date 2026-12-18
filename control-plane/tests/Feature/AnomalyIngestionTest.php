<?php

namespace Tests\Feature;

use App\Jobs\SendIncidentNotificationJob;
use App\Jobs\TriageIncidentJob;
use App\Models\TelemetryEvent;
use App\Services\Triage\AnomalyIngestionService;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class AnomalyIngestionTest extends TestCase
{
    public function test_upserts_active_episode_and_dispatches_triage_job(): void
    {
        Queue::fake();

        $repo = new InMemoryTriageRepository;
        $service = new AnomalyIngestionService($repo);

        $first = $service->handleStreamMessage([
            'event_type' => 'episode.triggered',
            'service_name' => 'checkout-api',
            'fingerprint' => 'deadbeef00000001',
            'severity' => 'ERROR',
            'payload' => json_encode([
                'message' => 'DB connection pool exhausted',
                'occurrence_count' => 1,
            ]),
        ]);

        $this->assertSame('open', $first->status);
        $this->assertSame(1, $first->occurrence_count);
        $this->assertStringContainsString('checkout-api', $first->title);

        Queue::assertPushedOn('triage', TriageIncidentJob::class, static function (TriageIncidentJob $job) use ($first): bool {
            return $job->episodeId === $first->id;
        });

        // Second message with count=50 updates existing active episode and escalates
        $second = $service->handleStreamMessage([
            'event_type' => 'episode.triggered',
            'service_name' => 'checkout-api',
            'fingerprint' => 'deadbeef00000001',
            'severity' => 'ERROR',
            'payload' => json_encode([
                'message' => 'DB connection pool exhausted',
                'occurrence_count' => 50,
            ]),
        ]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(50, $second->occurrence_count);
        $this->assertCount(1, $repo->episodes);
        Queue::assertPushed(TriageIncidentJob::class, 2);
        Queue::assertNotPushed(SendIncidentNotificationJob::class);
    }

    public function test_dispatches_notification_only_when_new_episode_triggers_and_channels_configured(): void
    {
        Queue::fake();
        config()->set('triage.notifications.slack_webhook_url', 'https://hooks.slack.test/123');

        $repo = new InMemoryTriageRepository;
        $service = new AnomalyIngestionService($repo);

        $episode = $service->handleStreamMessage([
            'event_type' => 'episode.triggered',
            'service_name' => 'checkout-api',
            'fingerprint' => 'notif-fp-1',
            'severity' => 'FATAL',
            'payload' => json_encode([
                'message' => 'Panic in checkout',
                'occurrence_count' => 1,
            ]),
        ]);

        Queue::assertPushedOn(
            'triage',
            SendIncidentNotificationJob::class,
            static fn (SendIncidentNotificationJob $job): bool => ($job->notificationPayload['episode_id'] ?? null) === $episode->id
                && ($job->notificationPayload['event_type'] ?? null) === 'episode.opened',
        );

        // Escalation trigger on same episode should not re-send episode.opened alert
        $service->handleStreamMessage([
            'event_type' => 'episode.triggered',
            'service_name' => 'checkout-api',
            'fingerprint' => 'notif-fp-1',
            'severity' => 'FATAL',
            'payload' => json_encode([
                'message' => 'Panic in checkout',
                'occurrence_count' => 50,
            ]),
        ]);

        Queue::assertPushed(SendIncidentNotificationJob::class, 1);
    }

    public function test_telemetry_event_model_is_read_only(): void
    {
        $event = new TelemetryEvent;
        $event->message = 'mutate';

        $this->expectException(LogicException::class);
        $event->save();
    }
}
