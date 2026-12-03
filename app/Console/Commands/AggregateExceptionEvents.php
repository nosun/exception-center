<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Nosun\ExceptionCenter\Center\DatabaseGroupAggregator;
use Throwable;

final class AggregateExceptionEvents extends Command
{
    protected $signature = 'exception-center:aggregate {--limit=500 : Maximum events per run}';
    protected $description = 'Incrementally group unprocessed events, counting each event exactly once';

    public function handle(): int
    {
        try {
            $count = (new DatabaseGroupAggregator(DB::connection()))->aggregate(max(1, (int) $this->option('limit')));
            $this->info("Aggregated {$count} event(s).");
            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->error('Aggregation failed (' . $failure::class . '). Check migrations and legacy aggregation review state.');
            return self::FAILURE;
        }
    }
}
