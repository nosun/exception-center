<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Center;

use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Reporting\FingerprintGenerator;

/** In-memory equivalent for tools and dependency-light consumers. */
final class GroupAggregator
{
    private array $groups = [];
    private array $events = [];

    public function __construct(
        private readonly FingerprintGenerator $fingerprints = new FingerprintGenerator(),
        private readonly int $reopenAfterSeconds = 86400,
    ) {}

    public function add(ExceptionEvent $event): array
    {
        if (isset($this->events[$event->eventId])) {
            return $this->groups[$this->events[$event->eventId]];
        }
        $fingerprint = $this->fingerprints->generate($event);
        $key = implode('|', [$event->context->projectCode, $event->context->repositoryCode,
            $fingerprint, $event->context->instanceCode, $event->context->environment]);
        $now = $event->occurredAt;
        $group = $this->groups[$key] ?? null;
        if ($group === null || ($group['status'] === 'resolved'
            && $now->getTimestamp() - $group['last_seen_at']->getTimestamp() > $this->reopenAfterSeconds)) {
            $group = [
                'fingerprint' => $fingerprint, 'project_code' => $event->context->projectCode,
                'repository_code' => $event->context->repositoryCode, 'instance_code' => $event->context->instanceCode,
                'environment' => $event->context->environment, 'category' => $event->category,
                'exception_type' => $event->exceptionType, 'severity' => $event->severity,
                'first_seen_at' => $now, 'last_seen_at' => $now, 'occurrence_count' => 0,
                'sample_event_id' => $event->eventId, 'status' => 'new',
            ];
        }
        $group['first_seen_at'] = min($group['first_seen_at'], $now);
        $group['last_seen_at'] = max($group['last_seen_at'], $now);
        $group['occurrence_count']++;
        if ($group['status'] === 'resolved' && $now > ($group['resolved_at'] ?? $group['last_seen_at'])) {
            $group['status'] = 'reopened';
        }
        $this->events[$event->eventId] = $key;
        return $this->groups[$key] = $group;
    }

    public function all(): array
    {
        return array_values($this->groups);
    }
}
