<?php

declare(strict_types=1);

use App\Models\Postmortem;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

$candidatePaths = array_filter([
    getcwd() ?: null,
    __DIR__.'/../control-plane',
    '/app',
]);

$basePath = null;
foreach ($candidatePaths as $candidate) {
    if (file_exists($candidate.'/vendor/autoload.php') && file_exists($candidate.'/bootstrap/app.php')) {
        $basePath = $candidate;
        break;
    }
}

if ($basePath === null) {
    fwrite(STDERR, "[seed_postmortems] Could not locate control-plane vendor/autoload.php and bootstrap/app.php.\n");
    exit(1);
}

require $basePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var LlmClient $llm */
$llm = $app->make(LlmClient::class);

$fixtures = [
    [
        'id' => '10000000-0000-4000-8000-000000000001',
        'service_name' => 'checkout-api',
        'title' => 'PostgreSQL Connection Pool Exhaustion Under Checkout Burst',
        'symptoms' => 'checkout-api throwing PoolAcquireTimeoutError: DB connection pool exhausted at Pool.acquire (pool.php:4) during traffic spikes.',
        'root_cause' => 'A configuration change lowered checkout_pool_max_connections() to 2, starving concurrent requests waiting for PostgreSQL connections.',
        'resolution' => 'Restore checkout_pool_max_connections() to 20 or higher and verify pool checkout tests pass.',
    ],
    [
        'id' => '10000000-0000-4000-8000-000000000002',
        'service_name' => 'checkout-api',
        'title' => 'Elevated Checkout Latency Due to Missing Order Index',
        'symptoms' => 'LATENCY_BREACH (>2000ms) alerts on POST /checkout with slow sequential scans on orders(customer_id, created_at).',
        'root_cause' => 'Unindexed lookup on orders table caused full table scans once row count exceeded 250k.',
        'resolution' => 'Create a composite index on orders (customer_id, created_at DESC) concurrently.',
    ],
];

$embeddedCount = 0;

foreach ($fixtures as $item) {
    $embedding = null;
    try {
        $text = $item['title']."\n".$item['symptoms']."\n".$item['root_cause'];
        $embedding = $llm->embed($text)->vector;
        $embeddedCount++;
    } catch (LlmProviderException|TokenBudgetExceededException $e) {
        fwrite(STDERR, "[seed_postmortems] embedding skipped for {$item['id']}: {$e->getMessage()}\n");
    }

    $postmortem = Postmortem::find($item['id']) ?? new Postmortem;
    $postmortem->id = $item['id'];
    $postmortem->service_name = $item['service_name'];
    $postmortem->title = $item['title'];
    $postmortem->symptoms = $item['symptoms'];
    $postmortem->root_cause = $item['root_cause'];
    $postmortem->resolution = $item['resolution'];
    $postmortem->embedding = $embedding;
    $postmortem->save();
}

echo json_encode([
    'seeded' => count($fixtures),
    'embedded' => $embeddedCount,
], JSON_THROW_ON_ERROR).PHP_EOL;
