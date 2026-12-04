<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Reporting;

use Nosun\ExceptionCenter\Data\ExceptionEvent;

final class FingerprintGenerator
{
    public function generate(ExceptionEvent $event): string
    {
        $reason = $this->missingColumnReason($event);
        if ($reason === null) {
            $reason = preg_replace('/\b[0-9a-f]{8}-[0-9a-f-]{27,}\b/i', ':uuid', $event->summary) ?? $event->summary;
            $reason = preg_replace('/\b\d{4,}\b/', ':number', $reason) ?? $reason;
        }
        return hash('sha256', implode("\n", [$event->context->projectCode, $event->context->repositoryCode,
            $event->context->instanceCode, $event->context->environment, $event->category,
            $event->exceptionType, $event->context->service, $event->context->operation, $reason]));
    }

    private function missingColumnReason(ExceptionEvent $event): ?string
    {
        // Only normalize a recognized database error with an identifiable UPDATE target.
        // Missing/truncated SQL keeps the existing fingerprint rather than guessing the table.
        if (!str_contains($event->summary, 'SQLSTATE[42S22]')
            || !preg_match("/Unknown column ['`\"]([a-z0-9_.]+)['`\"] in ['`\"]field list['`\"]/i", $event->summary, $column)) {
            return null;
        }
        $identifier = '(?:`[a-z0-9_]+`|"[a-z0-9_]+"|[a-z0-9_]+)';
        if (!preg_match('/\bSQL:\s*update\s+(' . $identifier . '(?:\s*\.\s*' . $identifier . ')*)\s+set\b/i', $event->summary, $table)) {
            return null;
        }
        $name = preg_replace('/[`"\s]/', '', $table[1]);
        return "sqlstate:42S22\nupdate\n{$name}\n{$column[1]}";
    }
}
