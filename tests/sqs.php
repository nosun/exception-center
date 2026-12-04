<?php

declare(strict_types=1);

use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\SqsClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Nosun\ExceptionCenter\Center\DatabaseGroupAggregator;
use Nosun\ExceptionCenter\Contracts\SqsTransport;
use Nosun\ExceptionCenter\Data\ExceptionContext;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\ExceptionReporter;
use Nosun\ExceptionCenter\Receiving\EventIngestor;
use Nosun\ExceptionCenter\Stores\SqsExceptionStore;
use Nosun\ExceptionCenter\Transport\AwsSqsTransport;
use Nosun\ExceptionCenter\Transport\EventCodec;
use Nosun\ExceptionCenter\Transport\SqsClientFactory;

function rejects(callable $work, string $message): void
{
    try {
        $work();
    } catch (Throwable) {
        check(true, $message);
        return;
    }
    check(false, $message);
}

function sqsEvent(string $time = '2026-11-17T08:00:00.000000Z', ?ExceptionContext $context = null, string $summary = 'failed order 12345'): ExceptionEvent
{
    $event = ExceptionEvent::manual('integration.shipping.failed', 'P2', $summary,
        source: $context ?? new ExceptionContext('tradeExpress', 'tradeManager', 'drw', 'testing', 'shipping'));
    return new ExceptionEvent($event->eventId, new DateTimeImmutable($time), $event->context,
        $event->category, $event->exceptionType, $event->severity, $event->summary,
        metadata: ['password' => 'SECRET-MUST-NOT-SURVIVE', 'shipment_id' => 12345]);
}

final class TestSqsTransport implements SqsTransport
{
    public array $sent = [];
    public array $messages = [];
    public array $deleted = [];
    public bool $failDelete = false;
    public bool $failSend = false;
    public function send(string $queueUrl, string $body): void
    {
        if ($this->failSend) {
            throw new RuntimeException('private SDK data');
        }
        $this->sent[] = $body;
    }
    public function receive(string $queueUrl, int $maxMessages, int $waitSeconds, int $visibilitySeconds): array
    {
        return $this->messages;
    }
    public function delete(string $queueUrl, string $receiptHandle): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('delete failed');
        }
        $this->deleted[] = $receiptHandle;
    }
}

$codec = new EventCodec();
$event = sqsEvent();
$wire = $codec->encode($event);
$decoded = $codec->decode($wire, 'testing');
check($decoded->eventId === $event->eventId && !str_contains($wire, 'SECRET-MUST-NOT-SURVIVE'), 'wire round trip preserves identity and redacts manual context');
$localTime = sqsEvent('2026-11-17T16:00:00.123456+08:00');
check(str_contains($codec->encode($localTime), '2026-11-17T08:00:00.123456Z'), 'wire timestamp is UTC with microseconds');
rejects(fn () => $codec->decode($wire, 'production'), 'consumer rejects another environment');
rejects(fn () => $codec->decode(str_replace('"schema_version":1', '"schema_version":2', $wire)), 'unknown schema is rejected');
rejects(fn () => $codec->decode(str_replace($event->eventId, 'bad-id', $wire)), 'invalid event ID is rejected');
rejects(fn () => $codec->decode(str_replace('2026-11-17', '2026-02-31', $wire)), 'invalid calendar date is rejected');
rejects(fn () => $codec->decode(str_repeat('x', EventCodec::MAX_BYTES + 1)), 'oversized inbound messages are rejected');
rejects(fn () => $codec->decode('null'), 'scalar messages are rejected');
$unsafe = new ExceptionEvent($event->eventId, $event->occurredAt,
    new ExceptionContext('tradeExpress', 'tradeManager', 'drw', 'testing', sourceUrl: 'https://user:pass@example.com/error?custom-secret=private#fragment'),
    'application', 'RuntimeException', 'P1', 'password=plain-secret Bearer auth-secret',
    stackTrace: "token=stack-secret\n-----BEGIN PRIVATE KEY-----\nprivate-bytes\n-----END PRIVATE KEY-----");
$safeWire = $codec->encode($unsafe);
check(!str_contains($safeWire, 'plain-secret') && !str_contains($safeWire, 'auth-secret')
    && !str_contains($safeWire, 'stack-secret') && !str_contains($safeWire, 'private-bytes')
    && !str_contains($safeWire, 'custom-secret') && !str_contains($safeWire, 'user:pass'), 'summary stack and source URL are sanitized before transport');
$large = new ExceptionEvent($event->eventId, $event->occurredAt, $event->context, 'business', 'test.large', 'P2', 'large',
    metadata: array_fill(0, 100, str_repeat('a', 4096)));
rejects(fn () => $codec->encode($large), 'outbound event byte budget is enforced');

$transport = new TestSqsTransport();
$reporter = new ExceptionReporter(new SqsExceptionStore(fn () => $transport, 'https://sqs.example.test/exception'));
check($reporter->capture($event) === $event->eventId && count($transport->sent) === 1, 'reporter sends through isolated SQS adapter');
$transport->failSend = true;
$logged = [];
$reporter = new ExceptionReporter(new SqsExceptionStore(fn () => $transport, 'https://sqs.example.test/exception'), logger: function ($message, $context) use (&$logged): void {
    $logged[] = $context;
    throw new RuntimeException('logger failed');
});
check($reporter->capture($event) === null && $logged === [['failure_class' => RuntimeException::class]], 'SDK and logger failures are fail-open without logging request data');
$recursive = null;
$recursive = new ExceptionReporter(new SqsExceptionStore(fn () => $transport, 'https://sqs.example.test/exception'), logger: function () use (&$recursive, $event): void {
    check($recursive->capture($event) === null, 'recursive logging does not trigger another report');
});
check($recursive->capture($event) === null, 'recursive logging is fail-open');

$factory = new SqsClientFactory();
$options = $factory->options(['region' => 'us-west-2', 'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret', 'token' => 'fake-token']]);
$credentials = ($options['credentials'])()->wait();
check($credentials->getAccessKeyId() === 'fake-key' && $credentials->getSecurityToken() === 'fake-token', 'explicit exception credentials and session token are used');
check($options['retries'] === 0 && $options['http']['timeout'] <= 1.0, 'sender has bounded timeouts and no automatic request retries');
check($factory->options(['region' => 'us-west-2'], true)['http']['timeout'] > 20, 'consumer read timeout exceeds long poll');
rejects(fn () => $factory->options(['region' => 'us-west-2', 'credentials' => ['key' => 'fake-key']]), 'incomplete credential pairs fail instead of falling back');
rejects(fn () => $factory->options(['region' => 'us-west-2', 'credentials' => ['token' => 'fake-token']]), 'orphan session token is rejected');
rejects(fn () => $factory->options(['region' => 'us-west-2', 'credentials' => ['key' => 'k', 'secret' => 's', 'profile' => 'other']]), 'ambiguous profile and static credentials fail');
$before = getenv('AWS_ACCESS_KEY_ID');
$factory->options(['region' => 'us-west-2', 'credentials' => ['key' => 'isolated', 'secret' => 'isolated']]);
check(getenv('AWS_ACCESS_KEY_ID') === $before, 'factory leaves global AWS environment unchanged');
$profile = $factory->options(['region' => 'us-west-2', 'credentials' => ['profile' => 'exception-center-nonexistent-test-profile']]);
rejects(fn () => ($profile['credentials'])()->wait(), 'missing explicit profile is not replaced by default credentials');
rejects(fn () => $factory->options(['region' => 'us-west-2', 'credentials' => ['file' => '/tmp/isolated']]), 'dedicated file requires a named profile');
rejects(fn () => $factory->options(['region' => 'us-west-2', 'credentials' => ['file' => 'relative', 'profile' => 'sender']]), 'dedicated file must use an absolute path');
$file = tempnam(sys_get_temp_dir(), 'exception-credentials-test-');
try {
    file_put_contents($file, "[sender]\naws_access_key_id = test-isolated-key\naws_secret_access_key = test-isolated-secret\n");
    chmod($file, 0600);
    $dedicated = $factory->options(['region' => 'us-west-2', 'credentials' => ['file' => $file, 'profile' => 'sender']]);
    check(($dedicated['credentials'])()->wait()->getAccessKeyId() === 'test-isolated-key', 'dedicated profile is read from only the selected file');
    $missing = $factory->options(['region' => 'us-west-2', 'credentials' => ['file' => $file, 'profile' => 'missing']]);
    rejects(fn () => ($missing['credentials'])()->wait(), 'missing profile in a dedicated file never falls back');
    $unreadable = $factory->options(['region' => 'us-west-2', 'credentials' => ['file' => $file . '.absent', 'profile' => 'sender']]);
    rejects(fn () => ($unreadable['credentials'])()->wait(), 'missing dedicated file never falls back');
    check(getenv('AWS_SHARED_CREDENTIALS_FILE') === false || getenv('AWS_SHARED_CREDENTIALS_FILE') !== $file, 'dedicated file does not change the global SDK credentials file');
} finally {
    unlink($file);
}

$mock = new MockHandler();
$mock->append(new Result(['MessageId' => 'm']), new Result(['Messages' => [['Body' => $wire, 'ReceiptHandle' => 'r']]]), new Result());
$sdk = new AwsSqsTransport(new SqsClient(['region' => 'us-west-2', 'version' => '2012-11-05', 'credentials' => ['key' => 'fake', 'secret' => 'fake'], 'handler' => $mock]));
$sdk->send('https://sqs.us-west-2.amazonaws.com/123456789012/exception', $wire);
$messages = $sdk->receive('https://sqs.us-west-2.amazonaws.com/123456789012/exception', 10, 20, 120);
$sdk->delete('https://sqs.us-west-2.amazonaws.com/123456789012/exception', $messages[0]['ReceiptHandle']);
check($messages[0]['Body'] === $wire && $mock->count() === 0, 'SDK send receive and delete work with mocked AWS responses');

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null,
    // The suite must exercise the reporter even when a developer's .env keeps production reporting disabled.
    'exception-center.enabled' => true, 'exception-center.environment' => 'testing', 'exception-center.sqs.consume_enabled' => true,
    'exception-center.sqs.queue_url' => 'https://sqs.example.test/exception']);
DB::purge('sqlite');
Artisan::call('migrate', ['--force' => true]);
$db = DB::connection();
require __DIR__ . "/fingerprint-repair.php";
$ingestor = new EventIngestor($db);
check($ingestor->ingest($wire, 'testing') && !$ingestor->ingest($wire, 'testing')
    && $db->table('exception_events')->count() === 1, 'repeated delivery inserts exactly one event');
$conflict = json_decode($wire, true);
$conflict['event']['summary'] = 'different content';
rejects(fn () => $ingestor->ingest(json_encode($conflict), 'testing'), 'same ID with different content is not acknowledged as duplicate');

$aggregate = new DatabaseGroupAggregator($db);
check($aggregate->aggregate(1) === 1 && $aggregate->aggregate(1) === 0, 'aggregation records event processing and is repeatable');
$older = sqsEvent('2026-11-16T08:00:00.000000Z');
$ingestor->ingest($codec->encode($older), 'testing');
$aggregate->aggregate(1);
$group = $db->table('exception_groups')->first();
check($group->occurrence_count === 2 && str_starts_with($group->first_seen_at, '2026-11-16')
    && str_starts_with($group->last_seen_at, '2026-11-17'), 'out-of-order older event counts and updates first seen');
for ($i = 0; $i < 7; $i++) {
    $ingestor->ingest($codec->encode(sqsEvent()), 'testing');
}
check($aggregate->aggregate(3) === 3 && $aggregate->aggregate(3) === 3 && $aggregate->aggregate(3) === 1
    && $db->table('exception_groups')->value('occurrence_count') === 9, 'incremental batches progress beyond the original first batch');
$dad = sqsEvent(context: new ExceptionContext('tradeExpress', 'tradeManager', 'dad', 'testing', 'shipping'));
$ingestor->ingest($codec->encode($dad), 'testing');
$aggregate->aggregate(10);
check($db->table('exception_groups')->count() === 2, 'different instances do not merge');

$db->table('exception_groups')->where('id', $group->id)->update(['status' => 'resolved', 'resolved_at' => '2026-11-18 00:00:00.000000']);
$ingestor->ingest($codec->encode(sqsEvent('2026-11-15T08:00:00.000000Z')), 'testing');
$aggregate->aggregate(10);
check($db->table('exception_groups')->where('id', $group->id)->value('status') === 'resolved', 'late event before resolution does not reopen a resolved group');
$ingestor->ingest($codec->encode(sqsEvent('2026-11-19T08:00:00.000000Z')), 'testing');
$aggregate->aggregate(10);
check($db->table('exception_groups')->where('id', $group->id)->value('status') === 'reopened', 'a new occurrence after resolution reopens the group');
$rollbackEvent = sqsEvent(context: new ExceptionContext('tradeExpress', 'tradeManager', 'rollback-site', 'testing', 'shipping'));
$ingestor->ingest($codec->encode($rollbackEvent), 'testing');
$groupCount = $db->table('exception_groups')->count();
$db->statement("CREATE TRIGGER fail_aggregation BEFORE UPDATE OF aggregated_at ON exception_events BEGIN SELECT RAISE(ABORT, 'test failure'); END");
rejects(fn () => $aggregate->aggregate(10), 'failed processing marker aborts the aggregation transaction');
check($db->table('exception_groups')->count() === $groupCount
    && $db->table('exception_events')->where('event_id', $rollbackEvent->eventId)->value('aggregated_at') === null,
    'failed aggregation does not leave a group or lose the pending event');
$db->statement('DROP TRIGGER fail_aggregation');
check($aggregate->aggregate(10) === 1, 'an interrupted aggregation can be retried');

$pendingOld = sqsEvent('2020-01-01T00:00:00.000000Z');
$ingestor->ingest($codec->encode($pendingOld), 'testing');
$db->table('exception_events')->whereIn('event_id', [$pendingOld->eventId, $rollbackEvent->eventId])->update(['reported_at' => '2000-01-01 00:00:00']);
Artisan::call('exception-center:prune', ['--days' => 1]);
check($db->table('exception_events')->where('event_id', $pendingOld->eventId)->exists()
    && !$db->table('exception_events')->where('event_id', $rollbackEvent->eventId)->exists(),
    'retention never deletes unaggregated events');

$db->table('exception_center_state')->insert(['name' => 'legacy_aggregation_requires_review', 'value' => '1']);
rejects(fn () => $aggregate->aggregate(1), 'legacy group counts require explicit migration review');
$db->table('exception_center_state')->delete();
check(Artisan::call('exception-center:health-check', ['--consumer' => true]) === 1, 'missing consumer heartbeat is unhealthy');

$fake = new TestSqsTransport();
$app->instance('exception-center.consumer-transport', $fake);
$consumerEvent = sqsEvent();
$fake->messages = [['Body' => $codec->encode($consumerEvent), 'ReceiptHandle' => 'receipt-1']];
check(Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 0]) === 0
    && $fake->deleted === ['receipt-1'] && $db->table('exception_events')->where('event_id', $consumerEvent->eventId)->exists(), 'consumer commits event before acknowledging');
check(Artisan::call('exception-center:health-check', ['--consumer' => true]) === 0, 'successful polling updates the consumer heartbeat');
$fake->deleted = [];
$fake->messages = [['Body' => '{bad-json', 'ReceiptHandle' => 'bad']];
check(Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 0]) === 1
    && $fake->deleted === [], 'invalid messages remain in SQS for retry and DLQ redrive');
$fake->messages = [['Body' => $codec->encode(sqsEvent()), 'ReceiptHandle' => 'retry']];
$fake->failDelete = true;
$beforeCount = $db->table('exception_events')->count();
check(Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 0]) === 1
    && $db->table('exception_events')->count() === $beforeCount + 1, 'delete failure leaves committed data available');
$fake->failDelete = false;
check(Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 0]) === 0
    && $db->table('exception_events')->count() === $beforeCount + 1, 'retry after failed deletion is idempotent');

// Keep the fake transport but remove the table to simulate an unavailable persistence layer.
$db->statement('ALTER TABLE exception_events RENAME TO unavailable_exception_events');
$fake->deleted = [];
$fake->messages = [['Body' => $codec->encode(sqsEvent()), 'ReceiptHandle' => 'db-down']];
check(Artisan::call('exception-center:consume-sqs', ['--once' => true, '--wait' => 0]) === 1
    && $fake->deleted === [], 'database failure never acknowledges the message');
$db->statement('ALTER TABLE unavailable_exception_events RENAME TO exception_events');

config(['exception-center.transport' => 'sqs', 'exception-center.sqs.credentials' => ['key' => 'incomplete']]);
$app->forgetInstance('exception-center.sender-transport');
$app->forgetInstance(\Nosun\ExceptionCenter\Contracts\ExceptionStore::class);
$app->forgetInstance(\Nosun\ExceptionCenter\Contracts\ExceptionReporter::class);
$app->forgetInstance(\Nosun\ExceptionCenter\ExceptionReporter::class);
$lazyReporter = $app->make(\Nosun\ExceptionCenter\Contracts\ExceptionReporter::class);
check($lazyReporter->capture(sqsEvent()) === null, 'invalid SDK configuration is caught within reporter rather than container construction');
config(['exception-center.sqs.consume_enabled' => false]);
check(Artisan::call('exception-center:consume-sqs', ['--once' => true]) === 0, 'consumer is disabled by default and can be stopped by configuration');
check(Artisan::call('migrate:rollback', ['--force' => true]) === 0, 'SQLite schema migrations roll back cleanly');

// Exercise the actual upgrade from pre-SQS tables containing historical group counts.
Artisan::call('migrate', ['--force' => true, '--path' => 'database/migrations/2026_01_01_000000_create_exception_center_tables.php']);
$db->table('exception_groups')->insert((array) $group);
(new \Nosun\ExceptionCenter\Stores\DatabaseExceptionStore($db->getPdo()))->insert($event);
Artisan::call('migrate', ['--force' => true, '--path' => 'database/migrations/2026_11_17_000000_add_sqs_ingestion_and_aggregation.php']);
check($db->table('exception_center_state')->where('name', 'legacy_aggregation_requires_review')->exists()
    && $db->table('exception_events')->whereNull('aggregated_at')->count() === 1, 'upgrade preserves existing events and requires review of legacy group counts');
rejects(fn () => (new DatabaseGroupAggregator($db))->aggregate(10), 'upgraded legacy database cannot silently double count');
check(!$ingestor->ingest($wire, 'testing'), 'an identical legacy PDO event is accepted as a duplicate after upgrade');
Artisan::call('migrate:rollback', ['--force' => true, '--step' => 1]);
check($db->table('exception_events')->count() === 1 && $db->table('exception_groups')->count() === 1,
    'rolling back the SQS migration preserves legacy event and group rows');
Artisan::call('migrate:rollback', ['--force' => true]);
