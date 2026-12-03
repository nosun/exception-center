<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Receiving;

use Illuminate\Database\Connection;
use Nosun\ExceptionCenter\Reporting\FingerprintGenerator;
use Nosun\ExceptionCenter\Transport\EventCodec;
use RuntimeException;

final class EventIngestor
{
    public function __construct(
        private readonly Connection $database,
        private readonly EventCodec $codec = new EventCodec(),
        private readonly FingerprintGenerator $fingerprints = new FingerprintGenerator(),
    ) {}

    /** Returns true for a new event, false for an identical retry. All other errors leave the message unacknowledged. */
    public function ingest(string $body, string $environment): bool
    {
        $event = $this->codec->decode($body, $environment);
        $hash = hash('sha256', $this->codec->encode($event));
        $data = $event->toArray();
        $data['context_json'] = json_encode($data['context_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data['fingerprint'] = $this->fingerprints->generate($event);
        $data['payload_hash'] = $hash;
        $data['reported_at'] = $data['created_at'] = $data['updated_at'] = gmdate('Y-m-d H:i:s');

        try {
            return $this->database->transaction(function () use ($data, $hash): bool {
                $existing = $this->database->table('exception_events')->where('event_id', $data['event_id'])->first();
                if ($existing !== null) {
                    $this->checkDuplicate($existing, $hash, $data);
                    return false;
                }
                $this->database->table('exception_events')->insert($data);
                return true;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $failure) {
            // A concurrent consumer may have committed this same event while we were inserting.
            $existing = $this->database->table('exception_events')->where('event_id', $event->eventId)->first();
            if ($existing === null) {
                throw $failure;
            }
            $this->checkDuplicate($existing, $hash, $data);
            return false;
        }
    }

    private function checkDuplicate(object $existing, string $hash, array $data): void
    {
        if ($existing->payload_hash !== null) {
            if (!hash_equals($existing->payload_hash, $hash)) {
                throw new RuntimeException('Conflicting content for an existing event ID.');
            }
            return;
        }
        // Existing PDO/imported records have no wire hash; compare only immutable event fields.
        foreach ($data as $key => $value) {
            if (in_array($key, ['payload_hash', 'fingerprint', 'reported_at', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $stored = $existing->{$key};
            if ($key === 'context_json') {
                if (json_decode($stored ?? '[]', true, 512, JSON_THROW_ON_ERROR) != json_decode($value, true, 512, JSON_THROW_ON_ERROR)) {
                    throw new RuntimeException('Conflicting legacy event context.');
                }
            } elseif ($key === 'occurred_at' && (new \DateTimeImmutable($stored))->format('Y-m-d H:i:s.u') === $value) {
                continue;
            } elseif ($stored !== $value) {
                throw new RuntimeException('Conflicting legacy event content.');
            }
        }
    }
}
