<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthCheckExceptionCenter extends Command
{
    protected $signature = 'exception-center:health-check {--consumer : Also require a recent SQS consumer heartbeat} {--max-age=120 : Maximum heartbeat age in seconds}';
    protected $description = 'Check local persistence and optionally SQS consumer liveness';

    public function handle(): int
    {
        try {
            DB::connection()->getPdo();
            if ($this->option('consumer')) {
                $heartbeat = DB::table('exception_center_state')->where('name', 'sqs_consumer_heartbeat')->value('value');
                if (!is_string($heartbeat) || time() - (new \DateTimeImmutable($heartbeat))->getTimestamp() > max(1, (int) $this->option('max-age'))) {
                    $this->error('SQS consumer heartbeat is missing or stale.');
                    return self::FAILURE;
                }
            }
            $this->info('Exception center health check passed.');
            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->error('Exception center health check failed (' . $failure::class . ').');
            return self::FAILURE;
        }
    }
}
