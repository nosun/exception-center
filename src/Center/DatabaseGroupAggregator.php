<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Center;

use Illuminate\Database\Connection;
use RuntimeException;

final class DatabaseGroupAggregator
{
    public function __construct(private readonly Connection $database) {}

    public function aggregate(int $limit): int
    {
        if ($this->database->table('exception_center_state')->where('name', 'legacy_aggregation_requires_review')->exists()) {
            throw new RuntimeException('Existing group counts require migration review before incremental aggregation. See docs/SQS部署与切换.md.');
        }
        $events = $this->database->table('exception_events')->whereNull('aggregated_at')->orderBy('id')->limit($limit)->get();
        $count = 0;
        foreach ($events as $candidate) {
            $count += $this->database->transaction(function () use ($candidate): int {
                $scope = hash('sha256', implode('\n', [$candidate->project_code, $candidate->repository_code,
                    $candidate->instance_code, $candidate->environment, $candidate->fingerprint]));
                $this->database->table('exception_group_scopes')->insertOrIgnore(['scope_key' => $scope]);
                if ($this->database->table('exception_group_scopes')->where('scope_key', $scope)->lockForUpdate()->first() === null) {
                    throw new RuntimeException('Unable to lock the exception group scope.');
                }
                $event = $this->database->table('exception_events')->where('id', $candidate->id)->lockForUpdate()->first();
                if ($event === null || $event->aggregated_at !== null) {
                    return 0;
                }
                $groups = $this->database->table('exception_groups')
                    ->where('project_code', $event->project_code)->where('repository_code', $event->repository_code)
                    ->where('instance_code', $event->instance_code)->where('environment', $event->environment)
                    ->where('fingerprint', $event->fingerprint);
                $group = (clone $groups)->whereNotIn('status', ['resolved', 'ignored'])->orderByDesc('id')->lockForUpdate()->first();
                if ($group === null) {
                    $group = (clone $groups)->where('first_seen_at', '<=', $event->occurred_at)->orderByDesc('first_seen_at')->lockForUpdate()->first()
                        ?? (clone $groups)->orderBy('first_seen_at')->lockForUpdate()->first();
                }
                $now = gmdate('Y-m-d H:i:s');
                if ($group === null) {
                    $groupId = $this->database->table('exception_groups')->insertGetId([
                        'fingerprint' => $event->fingerprint, 'project_code' => $event->project_code,
                        'repository_code' => $event->repository_code, 'instance_code' => $event->instance_code,
                        'environment' => $event->environment, 'category' => $event->category,
                        'exception_type' => $event->exception_type, 'severity' => $event->severity,
                        'first_seen_at' => $event->occurred_at, 'last_seen_at' => $event->occurred_at,
                        'occurrence_count' => 1, 'sample_event_id' => $event->event_id, 'status' => 'new',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                } else {
                    $groupId = $group->id;
                    $changes = [
                        'first_seen_at' => min($group->first_seen_at, $event->occurred_at),
                        'last_seen_at' => max($group->last_seen_at, $event->occurred_at),
                        'occurrence_count' => $group->occurrence_count + 1, 'updated_at' => $now,
                        'severity' => min($group->severity, $event->severity),
                    ];
                    if ($group->status === 'resolved' && $event->occurred_at > ($group->resolved_at ?? $group->last_seen_at)) {
                        $changes['status'] = 'reopened';
                    }
                    $this->database->table('exception_groups')->where('id', $groupId)->update($changes);
                }
                $this->database->table('exception_events')->where('id', $event->id)->update([
                    'group_id' => $groupId, 'aggregated_at' => $now, 'updated_at' => $now,
                ]);
                return 1;
            }, 3);
        }
        return $count;
    }
}
