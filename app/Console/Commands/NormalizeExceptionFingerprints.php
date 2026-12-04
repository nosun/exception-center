<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Nosun\ExceptionCenter\Center\FingerprintNormalizer;
use Throwable;

final class NormalizeExceptionFingerprints extends Command
{
    protected $signature = 'exception-center:normalize-fingerprints
        {--group=* : Explicit group IDs to review and merge}
        {--expect-events= : Reviewed event count, required when applying}
        {--apply : Apply the plan after stopping consumers, aggregation and scanners and backing up}';
    protected $description = 'Preview or repair explicitly selected duplicate groups without deleting history';

    public function handle(): int
    {
        $ids = $this->option('group');
        $expected = $this->option('expect-events');
        if ($ids === [] || array_filter($ids, static fn ($id): bool => !ctype_digit((string) $id) || (int) $id < 1)
            || ($expected !== null && (!ctype_digit((string) $expected) || (int) $expected < 1))) {
            $this->error('Specify positive group IDs and a positive expected event count.');
            return self::FAILURE;
        }
        try {
            $plan = (new FingerprintNormalizer(DB::connection()))->normalize(
                $ids, (bool) $this->option('apply'), $expected === null ? null : (int) $expected,
            );
            $this->line(json_encode(['applied' => (bool) $this->option('apply')] + $plan, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->error('Fingerprint repair refused (' . $failure::class . '). Review scope, counts and workflow state.');
            return self::FAILURE;
        }
    }
}
