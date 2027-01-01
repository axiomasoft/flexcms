<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use Flex\Runtime\Http\ProblemExceptionHandler;
use Flex\Runtime\Http\ProblemProjector;
use Flex\Runtime\Http\ProblemProjectorConfig;
use Flex\Runtime\Json\StrictJsonLexicalGuard;
use Flex\Wire\WireProtocol;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Psr\Log\LoggerInterface;

/** @internal Registers boundary strict-JSON guard and error projection services. */
final class OperationRuntimeBindings
{
    /**
     * Stateless runtime services: every instance is immutable, so singletons
     * never carry request state between requests of a long-lived worker.
     */
    public static function register(Application $app): void
    {
        $app->singleton(StrictJsonLexicalGuard::class, static fn (): StrictJsonLexicalGuard => new StrictJsonLexicalGuard);
        $app->singleton(ProblemProjectorConfig::class, static function (Application $app): ProblemProjectorConfig {
            $config = $app->make(ConfigRepository::class);
            $prefix = $config->get('runtime.problem_type_prefix');

            return ProblemProjectorConfig::forEnvironment(
                $app->environment(),
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:chassis:error:',
                (bool) $config->get('runtime.problem_emit_legacy_v1', true),
                (bool) $config->get('app.debug', false),
            );
        });
        $app->singleton(ProblemProjector::class, static fn (Application $app): ProblemProjector => new ProblemProjector($app->make(ProblemProjectorConfig::class)));
        $app->singleton(ProblemExceptionHandler::class, static fn (Application $app): ProblemExceptionHandler => new ProblemExceptionHandler(
            $app->make(ProblemProjector::class),
            $app->make(ProblemProjectorConfig::class)->errorUrnPrefix,
            self::logger($app),
            static function (): ?WireProtocol {
                $container = Container::getInstance();

                return $container->bound(WireProtocol::class) ? $container->make(WireProtocol::class) : null;
            },
        ));
    }

    private static function logger(Application $app): ?LoggerInterface
    {
        if (! $app->bound(LoggerInterface::class) && ! $app->bound('log')) {
            return null;
        }

        return $app->make(LoggerInterface::class);
    }
}
