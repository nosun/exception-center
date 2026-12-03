<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Contracts;

interface SqsTransport
{
    public function send(string $queueUrl, string $body): void;

    /** @return list<array<string, mixed>> */
    public function receive(string $queueUrl, int $maxMessages, int $waitSeconds, int $visibilitySeconds): array;

    public function delete(string $queueUrl, string $receiptHandle): void;
}
