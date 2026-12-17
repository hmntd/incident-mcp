<?php

namespace App\Console\Commands;

use App\Services\Triage\AnomalyIngestionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Throwable;

class ConsumeAnomalies extends Command
{
    protected $signature = 'triage:consume
        {--consumer= : Consumer name inside the Redis Stream group}
        {--block=5000 : Milliseconds to block waiting for stream entries}
        {--count=10 : Maximum messages per XREADGROUP batch}
        {--once : Read a single batch and exit}';

    protected $description = 'Consume anomaly triggers from the incident:anomalies Redis Stream and dispatch triage jobs.';

    public function handle(AnomalyIngestionService $ingestion): int
    {
        $connectionName = (string) config('triage.stream.connection', 'streams');
        $stream = (string) config('triage.stream.key', 'incident:anomalies');
        $group = (string) config('triage.stream.group', 'triage-workers');
        $consumer = (string) ($this->option('consumer') ?: gethostname().'-'.getmypid());
        $blockMs = max(0, (int) $this->option('block'));
        $count = max(1, (int) $this->option('count'));
        $once = (bool) $this->option('once');

        $shouldRun = true;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stop = static function () use (&$shouldRun): void {
                $shouldRun = false;
            };
            pcntl_signal(SIGINT, $stop);
            pcntl_signal(SIGTERM, $stop);
        }

        $redis = Redis::connection($connectionName)->client();
        $this->ensureConsumerGroup($redis, $stream, $group);

        $this->info("Listening on Redis Stream [{$stream}] as [{$group}/{$consumer}]...");

        while ($shouldRun) {
            try {
                $entries = $redis->xReadGroup($group, $consumer, [$stream => '>'], $count, $blockMs);
            } catch (Throwable $e) {
                $this->error("XREADGROUP failed: {$e->getMessage()}");
                if ($once) {
                    return self::FAILURE;
                }
                sleep(1);

                continue;
            }

            if (is_array($entries) && isset($entries[$stream]) && is_array($entries[$stream])) {
                foreach ($entries[$stream] as $messageId => $fields) {
                    if (! is_array($fields)) {
                        continue;
                    }

                    try {
                        $episode = $ingestion->handleStreamMessage($fields);
                        $redis->xAck($stream, $group, [(string) $messageId]);
                        $this->line(
                            "Processed [{$messageId}] -> episode {$episode->id} ({$episode->service_name}, count={$episode->occurrence_count})"
                        );
                    } catch (Throwable $e) {
                        $this->error("Failed to process stream entry [{$messageId}]: {$e->getMessage()}");
                    }
                }
            }

            if ($once) {
                break;
            }
        }

        $this->info('Anomaly consumer stopped.');

        return self::SUCCESS;
    }

    private function ensureConsumerGroup(mixed $redis, string $stream, string $group): void
    {
        try {
            $redis->xGroup('CREATE', $stream, $group, '0', true);
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }
}
