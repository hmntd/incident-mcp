<?php

namespace Tests\Unit;

use App\Models\IncidentEpisode;
use App\Services\Notifications\Channels\DiscordChannel;
use App\Services\Notifications\Channels\PagerDutyChannel;
use App\Services\Notifications\Channels\SlackChannel;
use App\Services\Notifications\Channels\TeamsChannel;
use App\Services\Notifications\Contracts\NotificationChannel;
use App\Services\Notifications\IncidentNotification;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class NotificationDispatcherTest extends TestCase
{
    public function test_dispatches_to_slack_discord_teams_and_pagerduty(): void
    {
        Http::fake([
            'https://hooks.slack.test/*' => Http::response(['ok' => true], 200),
            'https://discord.test/*' => Http::response(null, 204),
            'https://teams.test/*' => Http::response('1', 200),
            'https://events.pagerduty.test/*' => Http::response(['status' => 'success'], 202),
        ]);

        config()->set('app.url', 'http://incident-mcp.local');
        config()->set('triage.notifications.slack_webhook_url', 'https://hooks.slack.test/T00/B00/XXX');
        config()->set('triage.notifications.discord_webhook_url', 'https://discord.test/api/webhooks/123');
        config()->set('triage.notifications.teams_webhook_url', 'https://teams.test/webhook/123');
        config()->set('triage.notifications.pagerduty_routing_key', 'pd-routing-key');
        config()->set('triage.notifications.pagerduty_events_url', 'https://events.pagerduty.test/v2/enqueue');

        $dispatcher = new NotificationDispatcher;
        $this->assertSame(['slack', 'discord', 'teams', 'pagerduty'], $dispatcher->enabledChannelNames());

        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'deadbeef00000001',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 12,
            'suspected_commit' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        ]);
        $episode->id = '11111111-1111-4111-8111-111111111111';

        $notification = $dispatcher->buildPatchVerified($episode, [
            'summary' => 'Restored DB connection pool size to 20.',
        ]);

        $result = $dispatcher->send($notification);

        $this->assertSame(['slack', 'discord', 'teams', 'pagerduty'], $result['sent']);
        $this->assertSame([], $result['failed']);

        Http::assertSent(static fn (Request $req): bool => str_contains($req->url(), 'hooks.slack.test')
            && str_contains((string) $req['text'], 'Verified Patch Ready')
            && count($req['blocks']) === 4);

        Http::assertSent(static fn (Request $req): bool => str_contains($req->url(), 'discord.test')
            && $req['embeds'][0]['color'] === 1096065
            && $req['embeds'][0]['url'] === 'http://incident-mcp.local/episodes/11111111-1111-4111-8111-111111111111');

        Http::assertSent(static fn (Request $req): bool => str_contains($req->url(), 'teams.test')
            && $req['attachments'][0]['content']['type'] === 'AdaptiveCard');

        Http::assertSent(static fn (Request $req): bool => str_contains($req->url(), 'events.pagerduty.test')
            && $req['routing_key'] === 'pd-routing-key'
            && $req['event_action'] === 'trigger'
            && $req['payload']['custom_details']['patch_verified'] === true);
    }

    public function test_isolates_channel_failures_without_blocking_other_channels(): void
    {
        Http::fake([
            'https://hooks.slack.test/*' => Http::response('ok', 200),
        ]);

        $failing = new class implements NotificationChannel
        {
            public function name(): string
            {
                return 'broken';
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function send(IncidentNotification $notification): void
            {
                throw new RuntimeException('network timeout');
            }
        };

        $dispatcher = new NotificationDispatcher([
            $failing,
            new SlackChannel('https://hooks.slack.test/abc', 5),
            new DiscordChannel(null, 5),
            new TeamsChannel('', 5),
            new PagerDutyChannel(null),
        ]);

        $notification = new IncidentNotification(
            eventType: IncidentNotification::EVENT_EPISODE_OPENED,
            episodeId: '22222222-2222-4222-8222-222222222222',
            serviceName: 'billing-api',
            title: '[FATAL] billing-api: OOM',
            severity: 'FATAL',
            status: 'open',
            occurrenceCount: 1,
            fingerprint: 'fp-1',
            summary: null,
            suspectedCommit: null,
            episodeUrl: 'http://127.0.0.1:8000/episodes/22222222-2222-4222-8222-222222222222',
            patchVerified: false,
        );

        $result = $dispatcher->send($notification);

        $this->assertSame(['slack'], $result['sent']);
        $this->assertArrayHasKey('broken', $result['failed']);
    }
}
