<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter;

use Closure;
use Nosun\ExceptionCenter\Contracts\ExceptionReporter as ReporterContract;
use Nosun\ExceptionCenter\Contracts\ExceptionStore;
use Nosun\ExceptionCenter\Data\ExceptionContext;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Reporting\ThrowableNormalizer;
use Throwable;

final class ExceptionReporter implements ReporterContract
{
    private readonly ?Closure $logger;
    private bool $reporting = false;

    public function __construct(
        private readonly ExceptionStore $store,
        private readonly ThrowableNormalizer $normalizer = new ThrowableNormalizer(),
        ?callable $logger = null,
    ) {
        $this->logger = $logger === null ? null : Closure::fromCallable($logger);
    }

    public function report(Throwable $throwable, ?ExceptionContext $context = null): ?string
    {
        if ($context === null || $this->reporting) {
            return null;
        }
        try {
            return $this->capture($this->normalizer->normalize($throwable, $context));
        } catch (Throwable) {
            return null;
        }
    }

    public function capture(ExceptionEvent $event): ?string
    {
        if ($this->reporting) {
            return null;
        }
        $this->reporting = true;
        try {
            $this->store->insert($event);
            return $event->eventId;
        } catch (Throwable $failure) {
            try {
                // SDK exception text may contain request bodies, signed URLs or credentials.
                if ($this->logger !== null) {
                    ($this->logger)('Exception event could not be stored', ['failure_class' => $failure::class]);
                }
            } catch (Throwable) {
                // The logging path is fail-open as well.
            }
            return null;
        } finally {
            $this->reporting = false;
        }
    }
}
