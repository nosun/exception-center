<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Support;

use Illuminate\Support\ServiceProvider;
use Nosun\ExceptionCenter\Contracts\ExceptionReporter as ReporterContract;
use Nosun\ExceptionCenter\Contracts\ExceptionStore;
use Nosun\ExceptionCenter\ExceptionReporter;
use Nosun\ExceptionCenter\Reporting\ThrowableNormalizer;
use Nosun\ExceptionCenter\Stores\DatabaseExceptionStore;
use Nosun\ExceptionCenter\Stores\DeferredExceptionStore;
use Nosun\ExceptionCenter\Stores\NullExceptionStore;
use Nosun\ExceptionCenter\Stores\SqsExceptionStore;
use Nosun\ExceptionCenter\Transport\AwsSqsTransport;
use Nosun\ExceptionCenter\Transport\SqsClientFactory;

final class ExceptionCenterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config.php', 'exception-center');
        $this->app->singleton('exception-center.sender-transport', fn ($app) => new AwsSqsTransport(
            $app->make(SqsClientFactory::class)->make($app['config']->get('exception-center.sqs', [])),
        ));
        $this->app->singleton('exception-center.consumer-transport', fn ($app) => new AwsSqsTransport(
            $app->make(SqsClientFactory::class)->make($app['config']->get('exception-center.sqs', []), true),
        ));
        $this->app->singleton(ExceptionStore::class, function ($app) {
            if (!$app['config']->get('exception-center.enabled', true)) {
                return new NullExceptionStore();
            }
            // Resolve both database and SDK connections inside insert(), within the fail-open boundary.
            return new DeferredExceptionStore(function () use ($app): ExceptionStore {
                $config = $app['config']->get('exception-center');
                return match ($config['transport']) {
                    'sqs' => new SqsExceptionStore(
                        fn () => $app->make('exception-center.sender-transport'),
                        (string) $config['sqs']['queue_url'],
                    ),
                    'database' => new DatabaseExceptionStore($app->make('db')->connection($config['connection'])->getPdo()),
                    default => throw new \InvalidArgumentException('Unsupported exception transport.'),
                };
            });
        });
        $this->app->singleton(ReporterContract::class, fn ($app) => new ExceptionReporter(
            $app->make(ExceptionStore::class), new ThrowableNormalizer(),
            fn ($message, $context = []) => $app->make('log')->warning($message, $context),
        ));
        $this->app->alias(ReporterContract::class, ExceptionReporter::class);
        $this->app->singleton(ExceptionContextFactory::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config.php' => config_path('exception-center.php')], 'exception-center-config');
        }
    }
}
