<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Stores;

use Closure;
use InvalidArgumentException;
use Nosun\ExceptionCenter\Contracts\ExceptionStore;
use Nosun\ExceptionCenter\Contracts\SqsTransport;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Transport\EventCodec;

final class SqsExceptionStore implements ExceptionStore
{
    /** Resolve the client lazily so credential/configuration failures are caught by the reporter. */
    public function __construct(
        private readonly Closure $transport,
        private readonly string $queueUrl,
        private readonly EventCodec $codec = new EventCodec(),
    ) {}

    public function insert(ExceptionEvent $event): void
    {
        if (!filter_var($this->queueUrl, FILTER_VALIDATE_URL) || parse_url($this->queueUrl, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException('An HTTPS exception SQS queue URL is required.');
        }
        $body = $this->codec->encode($event);
        /** @var SqsTransport $transport */
        $transport = ($this->transport)();
        $transport->send($this->queueUrl, $body);
    }
}
