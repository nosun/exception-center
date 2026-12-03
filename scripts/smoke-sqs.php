<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Nosun\ExceptionCenter\Contracts\SqsTransport;
use Nosun\ExceptionCenter\Data\ExceptionContext;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\ExceptionReporter;
use Nosun\ExceptionCenter\Stores\SqsExceptionStore;
use Nosun\ExceptionCenter\Transport\AwsSqsTransport;
use Nosun\ExceptionCenter\Transport\EventCodec;
use Nosun\ExceptionCenter\Transport\SqsClientFactory;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['profile:', 'region:', 'queue-url:', 'help']);
if (isset($options['help']) || !isset($options['profile'], $options['region'], $options['queue-url'])) {
    echo "Usage: php scripts/smoke-sqs.php --profile=NAME --region=REGION --queue-url=STAGING_QUEUE_URL\n";
    echo "Requires an empty, exclusive exception-center-staging queue and its empty DLQ.\n";
    echo "Sends synthetic events, preserves an isolated local SQLite database, and never purges queues.\n";
    exit(isset($options['help']) ? 0 : 1);
}

$checks = [];
$database = null;
try {
    $region = (string) $options['region'];
    $queue = (string) $options['queue-url'];
    $path = explode('/', trim((string) parse_url($queue, PHP_URL_PATH), '/'));
    if (parse_url($queue, PHP_URL_SCHEME) !== 'https'
        || parse_url($queue, PHP_URL_HOST) !== 'sqs.' . $region . '.amazonaws.com'
        || $path !== ['565898366199', 'exception-center-staging']) {
        throw new InvalidArgumentException('Only the dedicated drw-account staging queue is allowed.');
    }
    $sqsConfig = [
        'region' => $region, 'queue_url' => $queue, 'consume_enabled' => true,
        'credentials' => ['profile' => (string) $options['profile']],
        'wait_seconds' => 1, 'visibility_seconds' => 120,
        'connect_timeout_ms' => 2000, 'send_timeout_ms' => 5000,
    ];
    $client = (new SqsClientFactory())->make($sqsConfig, true);
    $dlq = $queue . '-dlq';
    $check = static function (bool $condition, string $name) use (&$checks): void {
        if (!$condition) {
            throw new RuntimeException($name);
        }
        $checks[] = $name;
        echo 'PASS: ' . $name . "\n";
    };
    foreach ([$queue, $dlq] as $url) {
        $attributes = $client->getQueueAttributes([
            'QueueUrl' => $url,
            'AttributeNames' => ['ApproximateNumberOfMessages', 'ApproximateNumberOfMessagesNotVisible', 'ApproximateNumberOfMessagesDelayed'],
        ])->get('Attributes');
        $check(array_sum(array_map('intval', $attributes)) === 0, 'Exclusive test queue is initially empty: ' . basename($url));
    }

    $app = require __DIR__ . '/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $directory = __DIR__ . '/../storage/app/sqs-smoke';
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create the isolated test directory.');
    }
    $database = $directory . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sqlite';
    $file = fopen($database, 'x');
    if ($file === false) {
        throw new RuntimeException('Could not create the isolated test database.');
    }
    fclose($file);
    chmod($database, 0600);
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.database' => $database,
        'database.connections.sqlite.url' => null,
        'exception-center.environment' => 'staging', 'exception-center.sqs' => $sqsConfig,
    ]);
    DB::purge('sqlite');
    $check(Artisan::call('migrate', ['--force' => true]) === 0, 'Local isolated schema migrated');
    $codec = new EventCodec();
    $context = new ExceptionContext('exception-center-smoke', 'exception-center', 'drw', 'staging', 'smoke', 'sqs.live-test');
    $makeEvent = static function (DateTimeImmutable $time) use ($context): ExceptionEvent {
        $base = ExceptionEvent::manual('smoke.communication.failed', 'P3', 'Synthetic SQS smoke event', source: $context);
        return new ExceptionEvent($base->eventId, $time, $context, 'application', $base->exceptionType,
            $base->severity, $base->summary, metadata: ['password' => 'synthetic-redaction-marker']);
    };
    $newer = $makeEvent(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $older = $makeEvent($newer->occurredAt->modify('-1 hour'));
    $dbFailure = $makeEvent($newer->occurredAt->modify('+1 minute'));
    $poison = $makeEvent($newer->occurredAt->modify('+2 minutes'));
    $allowed = [$newer->eventId, $older->eventId, $dbFailure->eventId, $poison->eventId];
    file_put_contents($database . '.manifest.json', json_encode(['queue_url' => $queue, 'database' => realpath($database), 'event_ids' => $allowed, 'started_at' => gmdate('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    // Track receipts only in memory to make our own retryable fixture immediately visible.
    $probe = new class(new AwsSqsTransport($client), $allowed) implements SqsTransport {
        public array $receipts = [];
        public function __construct(private SqsTransport $inner, private array $allowed) {}
        public function send(string $queueUrl, string $body): void { $this->inner->send($queueUrl, $body); }
        public function receive(string $queueUrl, int $maxMessages, int $waitSeconds, int $visibilitySeconds): array
        {
            $this->receipts = [];
            $messages = $this->inner->receive($queueUrl, $maxMessages, $waitSeconds, $visibilitySeconds);
            foreach ($messages as $message) {
                $body = json_decode($message['Body'], true, 16, JSON_THROW_ON_ERROR);
                if (!in_array($body['event']['event_id'] ?? null, $this->allowed, true)) {
                    throw new RuntimeException('Unexpected traffic in the exclusive test queue; stopping without acknowledging.');
                }
                $this->receipts[] = $message['ReceiptHandle'];
            }
            return $messages;
        }
        public function delete(string $queueUrl, string $receiptHandle): void { $this->inner->delete($queueUrl, $receiptHandle); }
    };
    $app->instance('exception-center.consumer-transport', $probe);
    $reporter = new ExceptionReporter(new SqsExceptionStore(fn () => $probe, $queue));
    foreach ([$newer, $newer, $older] as $event) {
        $check($reporter->capture($event) === $event->eventId, 'Producer accepted event ' . $event->eventId);
    }
    $check(Artisan::call('exception-center:consume-sqs', ['--max-polls' => 6, '--wait' => 1]) === 0, 'Real SQS messages committed and acknowledged');
    $check(DB::table('exception_events')->count() === 2, 'Duplicate event is stored once');
    $check(!str_contains((string) DB::table('exception_events')->value('context_json'), 'synthetic-redaction-marker'), 'Stored context is redacted');
    for ($i = 0; $i < 3; $i++) {
        $check(Artisan::call('exception-center:aggregate', ['--limit' => 1]) === 0, 'Incremental aggregation pass ' . ($i + 1));
    }
    $group = DB::table('exception_groups')->first();
    $check(DB::table('exception_groups')->count() === 1 && $group->occurrence_count === 2
        && $group->first_seen_at === $older->occurredAt->format('Y-m-d H:i:s.u')
        && $group->last_seen_at === $newer->occurredAt->format('Y-m-d H:i:s.u'), 'Out-of-order aggregation and repeat safety');

    $check($reporter->capture($dbFailure) === $dbFailure->eventId, 'Database-failure fixture accepted by real SQS');
    $failureReceipts = [];
    DB::statement('ALTER TABLE exception_events RENAME TO exception_events_unavailable');
    try {
        for ($attempt = 0; $attempt < 4 && $failureReceipts === []; $attempt++) {
            $code = Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 2]);
            $failureReceipts = $probe->receipts;
        }
        $check($failureReceipts !== [] && $code === 1, 'Unavailable local event table causes consumer failure');
        $check(!DB::table('exception_events_unavailable')->where('event_id', $dbFailure->eventId)->exists(), 'Failed persistence did not create a local event');
    } finally {
        DB::statement('ALTER TABLE exception_events_unavailable RENAME TO exception_events');
    }
    foreach ($failureReceipts as $receipt) {
        // This also verifies the consumer did not already delete the uncommitted message.
        $client->changeMessageVisibility(['QueueUrl' => $queue, 'ReceiptHandle' => $receipt, 'VisibilityTimeout' => 0]);
    }
    $check(Artisan::call('exception-center:consume-sqs', ['--max-polls' => 3, '--wait' => 1]) === 0, 'Unacknowledged message is consumed after database recovery');
    $check(DB::table('exception_events')->where('event_id', $dbFailure->eventId)->count() === 1, 'Database recovery fixture persisted exactly once');
    $check(Artisan::call('exception-center:aggregate', ['--limit' => 1]) === 0
        && DB::table('exception_groups')->value('occurrence_count') === 3, 'Recovered event is counted once');

    $invalid = json_decode($codec->encode($poison), true, 16, JSON_THROW_ON_ERROR);
    $invalid['schema_version'] = 999;
    $client->sendMessage(['QueueUrl' => $queue, 'MessageBody' => json_encode($invalid, JSON_THROW_ON_ERROR)]);
    $deadLetter = null;
    for ($attempt = 0; $attempt < 12 && $deadLetter === null; $attempt++) {
        Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 1]);
        foreach ($probe->receipts as $receipt) {
            $client->changeMessageVisibility(['QueueUrl' => $queue, 'ReceiptHandle' => $receipt, 'VisibilityTimeout' => 0]);
        }
        $messages = $client->receiveMessage(['QueueUrl' => $dlq, 'MaxNumberOfMessages' => 1, 'WaitTimeSeconds' => 1])->get('Messages') ?? [];
        if ($messages !== []) {
            $body = json_decode($messages[0]['Body'], true, 16, JSON_THROW_ON_ERROR);
            $check(($body['event']['event_id'] ?? null) === $poison->eventId, 'Only our invalid fixture reached DLQ');
            $deadLetter = $messages[0];
        }
    }
    $check($deadLetter !== null, 'Invalid schema retries reach the real DLQ');
    $check(!DB::table('exception_events')->where('event_id', $poison->eventId)->exists(), 'Rejected fixture was never persisted');
    $check($reporter->capture($poison) === $poison->eventId, 'Corrected DLQ fixture republished with original event ID');
    $check(Artisan::call('exception-center:consume-sqs', ['--max-polls' => 3, '--wait' => 1]) === 0
        && DB::table('exception_events')->where('event_id', $poison->eventId)->exists(), 'Corrected fixture saved before removing DLQ copy');
    $check(Artisan::call('exception-center:aggregate', ['--limit' => 1]) === 0, 'Corrected DLQ fixture is aggregated');
    $check(DB::table('exception_events')->count() === 4 && DB::table('exception_groups')->value('occurrence_count') === 4
        && DB::table('exception_events')->whereNull('aggregated_at')->count() === 0, 'All four distinct synthetic events are saved and counted once');
    $client->deleteMessage(['QueueUrl' => $dlq, 'ReceiptHandle' => $deadLetter['ReceiptHandle']]);
    $check(Artisan::call('exception-center:health-check', ['--consumer' => true]) === 0, 'Consumer heartbeat is healthy');
    $result = ['queue_url' => $queue, 'database' => realpath($database), 'event_ids' => $allowed, 'checks' => $checks, 'finished_at' => gmdate('c')];
    file_put_contents($database . '.result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    echo count($checks) . " live checks passed. Local evidence: " . $database . ".result.json\n";
} catch (Throwable $failure) {
    // SDK messages may contain signed requests and payloads. Report types only.
    fwrite(STDERR, 'Live test failed: ' . $failure::class . '. Synthetic fixtures may remain for inspection. Local database: ' . ($database ?? 'not created') . "\n");
    exit(1);
}
