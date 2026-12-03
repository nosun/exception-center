<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Stores;

use Closure;
use Nosun\ExceptionCenter\Contracts\ExceptionStore;
use Nosun\ExceptionCenter\Data\ExceptionEvent;

/** Delay connection/configuration resolution until the reporter's fail-open boundary. */
final class DeferredExceptionStore implements ExceptionStore
{
    public function __construct(private readonly Closure $resolve) {}

    public function insert(ExceptionEvent $event): void
    {
        ($this->resolve)()->insert($event);
    }
}
