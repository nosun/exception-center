<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nosun\ExceptionCenter\Receiving\EventIngestor;
use Throwable;

final class ConsumeSqsExceptionEvents extends Command
{
    protected $signature = 'exception-center:consume-sqs
        {--once : Poll once and exit}
        {--max-polls=0 : Maximum polls, zero runs continuously}
        {--max-messages=10 : Messages per poll, 1-10}
        {--wait= : Long polling seconds, 0-20}';
    protected $description = 'Persist SQS exception events locally and acknowledge only committed messages';
    private bool $running = true;

    public function handle(): int
    {
        if (!config('exception-center.sqs.consume_enabled', false)) {
            $this->info('Exception SQS consumption is disabled.');
            return self::SUCCESS;
        }
        $config = config('exception-center.sqs');
        $queue = (string) ($config['queue_url'] ?? '');
        $environment = trim((string) config('exception-center.environment', ''));
        $wait = $this->option('wait') === null ? (int) $config['wait_seconds'] : (int) $this->option('wait');
        $maxPolls = (int) $this->option('max-polls');
        $maxMessages = (int) $this->option('max-messages');
        $visibility = (int) $config['visibility_seconds'];
        if (parse_url($queue, PHP_URL_SCHEME) !== 'https' || !filter_var($queue, FILTER_VALIDATE_URL)
            || $environment === '' || $wait < 0 || $wait > 20 || $visibility < 1 || $visibility > 43200
            || $maxMessages < 1 || $maxMessages > 10 || $maxPolls < 0) {
            $this->error('Invalid exception SQS configuration or consumer arguments.');
            return self::FAILURE;
        }
        try {
            $transport = $this->laravel->make('exception-center.consumer-transport');
            $ingestor = new EventIngestor(DB::connection());
        } catch (Throwable $failure) {
            $this->safeFailure($failure, 'initialize');
            return self::FAILURE;
        }
        $this->running = true;
        $previous = [];
        if (function_exists('pcntl_async_signals')) {
            $async = pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                $previous[$signal] = pcntl_signal_get_handler($signal);
                pcntl_signal($signal, function (): void { $this->running = false; });
            }
        }
        $polls = $saved = $duplicates = $failed = 0;
        try {
            do {
                try {
                    $messages = $transport->receive($queue, $maxMessages, $wait, $visibility);
                } catch (Throwable $failure) {
                    $this->safeFailure($failure, 'receive');
                    return self::FAILURE; // Supervisor/systemd handles bounded restart backoff.
                }
                $polls++;
                foreach ($messages as $message) {
                    if (!$this->running) {
                        break;
                    }
                    try {
                        $receipt = $message['ReceiptHandle'] ?? '';
                        if (!is_string($receipt) || $receipt === '' || !is_string($message['Body'] ?? null)) {
                            throw new \InvalidArgumentException('Malformed SQS message.');
                        }
                        $inserted = $ingestor->ingest($message['Body'], $environment);
                        $transport->delete($queue, $receipt);
                        $inserted ? $saved++ : $duplicates++;
                    } catch (Throwable $failure) {
                        $failed++;
                        $this->safeFailure($failure, 'persist-or-acknowledge');
                    }
                }
                try {
                    DB::table('exception_center_state')->updateOrInsert(
                        ['name' => 'sqs_consumer_heartbeat'], ['value' => gmdate('c')],
                    );
                } catch (Throwable $failure) {
                    $this->safeFailure($failure, 'heartbeat');
                    return self::FAILURE;
                }
            } while ($this->running && !$this->option('once') && ($maxPolls === 0 || $polls < $maxPolls));
        } finally {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            if (isset($async)) {
                pcntl_async_signals($async);
            }
        }
        $this->info("Saved {$saved}, duplicate {$duplicates}, failed {$failed}.");
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function safeFailure(Throwable $failure, string $phase): void
    {
        $this->error('Exception SQS failure at ' . $phase . ' (' . $failure::class . '). Message remains retryable.');
        try {
            Log::warning('Exception SQS consumer failure', ['phase' => $phase, 'failure_class' => $failure::class]);
        } catch (Throwable) {
        }
    }
}
