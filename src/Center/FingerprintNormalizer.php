<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Center;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Nosun\ExceptionCenter\Data\ExceptionContext;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Reporting\FingerprintGenerator;
use RuntimeException;

/** Explicit, reviewed group repair. Stop consumers, aggregation and scanners before applying. */
final class FingerprintNormalizer
{
    public function __construct(
        private readonly Connection $database,
        private readonly FingerprintGenerator $fingerprints = new FingerprintGenerator(),
    ) {}

    public function normalize(array $groupIds, bool $apply = false, ?int $expectedEvents = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $groupIds)));
        sort($ids);
        if ($ids === [] || min($ids) < 1 || count($ids) > 100) {
            throw new RuntimeException('Specify 1 to 100 positive group IDs.');
        }
        if ($apply && ($expectedEvents === null || $expectedEvents < 1)) {
            throw new RuntimeException('Applying requires the reviewed expected event count.');
        }
        return $this->database->transaction(function () use ($ids, $apply, $expectedEvents): array {
            $groups = $this->database->table('exception_groups')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($groups->count() !== count($ids)) {
                throw new RuntimeException('A requested group is missing.');
            }
            $primary = $groups->first();
            $events = $this->database->table('exception_events')->whereIn('group_id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($events->isEmpty() || ($expectedEvents !== null && $events->count() !== $expectedEvents)) {
                throw new RuntimeException('Event count differs from the reviewed plan.');
            }
            $fingerprint = null;
            foreach ($events as $event) {
                foreach (['project_code', 'repository_code', 'instance_code', 'environment', 'category', 'exception_type'] as $field) {
                    if ($event->{$field} !== $primary->{$field}) {
                        throw new RuntimeException('An event differs from its group scope.');
                    }
                }
                if ($event->aggregated_at === null) {
                    throw new RuntimeException('Selected events must already be aggregated.');
                }
                $current = $this->fingerprints->generate(new ExceptionEvent(
                    $event->event_id, new DateTimeImmutable($event->occurred_at), ExceptionContext::fromArray((array) $event),
                    $event->category, $event->exception_type, $event->severity, $event->summary,
                ));
                if ($fingerprint !== null && $fingerprint !== $current) {
                    throw new RuntimeException('Selected groups do not share a normalized fingerprint.');
                }
                $fingerprint = $current;
            }
            $count = 0;
            foreach ($groups as $group) {
                foreach (['project_code', 'repository_code', 'instance_code', 'environment', 'category', 'exception_type'] as $field) {
                    if ($group->{$field} !== $primary->{$field}) {
                        throw new RuntimeException('Selected groups cross a scope boundary.');
                    }
                }
                $linked = $events->where('group_id', $group->id)->count();
                if ($linked !== (int) $group->occurrence_count) {
                    throw new RuntimeException('Retained events do not match historical counts; manual review required.');
                }
                $alias = $group->id !== $primary->id && $group->status === 'ignored'
                    && $group->resolution_code === 'fingerprint_merged'
                    && $group->resolution_summary === "Merged into group {$primary->id}" && $linked === 0;
                if (!$alias && (!in_array($group->status, ['new', 'reopened', 'needs_human'], true)
                    || $group->status !== $primary->status || $group->assigned_agent !== null
                    || $group->lease_until !== null || $group->resolution_code !== null || $group->resolved_at !== null)) {
                    throw new RuntimeException('Group workflow state requires manual review.');
                }
                $count += $linked;
            }
            $collisions = $this->database->table('exception_groups')->whereNotIn('id', $ids)->where('fingerprint', $fingerprint);
            foreach (['project_code', 'repository_code', 'instance_code', 'environment'] as $field) {
                $collisions->where($field, $primary->{$field});
            }
            if ($collisions->exists() || $this->database->table('exception_dispatches')->whereIn('group_id', $ids)->exists()
                || $this->database->table('exception_notifications')->whereIn('group_id', $ids)->where('status', '!=', 'sent')->exists()) {
                throw new RuntimeException('Existing canonical group or outstanding workflow requires manual review.');
            }
            $aliases = array_values(array_diff($ids, [(int) $primary->id]));
            $changes = $events->filter(static fn ($event): bool => $event->fingerprint !== $fingerprint || $event->group_id !== $primary->id)->count();
            $plan = ['group_ids' => $ids, 'primary_group_id' => (int) $primary->id, 'alias_group_ids' => $aliases,
                'event_count' => $count, 'changed_events' => $changes, 'fingerprint' => $fingerprint];
            if (!$apply || ($changes === 0 && $primary->fingerprint === $fingerprint)) {
                return $plan;
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->database->table('exception_events')->whereIn('group_id', $ids)->update([
                'fingerprint' => $fingerprint, 'group_id' => $primary->id, 'updated_at' => $now,
            ]);
            $this->database->table('exception_groups')->where('id', $primary->id)->update([
                'fingerprint' => $fingerprint, 'occurrence_count' => $count,
                'first_seen_at' => $events->min('occurred_at'), 'last_seen_at' => $events->max('occurred_at'),
                'severity' => $groups->min('severity'), 'updated_at' => $now,
            ]);
            // Keep original group IDs, delivery receipts, payloads and dedupe keys as audit history.
            $this->database->table('exception_groups')->whereIn('id', $aliases)->update([
                'status' => 'ignored', 'occurrence_count' => 0, 'resolution_code' => 'fingerprint_merged',
                'resolution_summary' => "Merged into group {$primary->id}", 'updated_at' => $now,
            ]);
            return $plan;
        });
    }
}
