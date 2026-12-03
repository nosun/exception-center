<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneExceptionData extends Command
{
    protected $signature = 'exception-center:prune {--days= : Retention days since receipt}';
    protected $description = 'Prune already aggregated events after the receipt-based retention period';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('exception-center.retention_days', 90)));
        $deleted = DB::table('exception_events')->whereNotNull('aggregated_at')
            ->where('reported_at', '<', gmdate('Y-m-d H:i:s', time() - $days * 86400))->delete();
        $this->info("Pruned {$deleted} event(s).");
        return self::SUCCESS;
    }
}
