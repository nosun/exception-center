<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Stores;

use DateTimeImmutable;
use DateTimeZone;
use Nosun\ExceptionCenter\Contracts\ExceptionStore;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Reporting\FingerprintGenerator;
use Nosun\ExceptionCenter\Transport\EventCodec;
use PDO;

final class DatabaseExceptionStore implements ExceptionStore
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FingerprintGenerator $fingerprints = new FingerprintGenerator(),
    ) {}

    public function insert(ExceptionEvent $event): void
    {
        $codec = new EventCodec();
        $event = $codec->decode($codec->encode($event));
        $data = $event->toArray();
        $data['fingerprint'] = $this->fingerprints->generate($event);
        $data['context_json'] = json_encode($data['context_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data['reported_at'] = $data['created_at'] = $data['updated_at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        // All column names come from the fixed DTO, never from caller-provided context keys.
        $columns = array_keys($data);
        $statement = $this->pdo->prepare('INSERT INTO exception_events (' . implode(',', $columns)
            . ') VALUES (:' . implode(',:', $columns) . ')');
        $statement->execute($data);
    }
}
