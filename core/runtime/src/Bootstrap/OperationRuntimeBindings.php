<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use DomainException;
use Flex\Runtime\Enums\RuntimeTopology;
use Flex\Runtime\Http\ProblemExceptionHandler;
use Flex\Runtime\Http\ProblemProjector;
use Flex\Runtime\Http\ProblemProjectorConfig;
use Flex\Runtime\Json\StrictJsonLexicalGuard;
use Flex\Runtime\Operations\OperationPipeline;
use Flex\Runtime\Operations\PipelineHooks;
use Flex\Wire\WireProtocol;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Psr\Log\LoggerInterface;

/** @internal Registers the operation pipeline and its boundary error projection. */
final class OperationRuntimeBindings
{
    /**
     * Stateless operation runtime services: every instance is immutable, so singletons/scoped
     * bindings never carry request state between requests of a long-lived worker.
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
        // PipelineHooks are supplied by the host cell bridge; resolution fails closed until bound.
        $app->scoped(OperationPipeline::class, static function (Application $app): OperationPipeline {
            $rawTopology = $app->bound('config')
                ? $app->make(ConfigRepository::class)->get('runtime.topology', RuntimeTopology::Classic->value)
                : RuntimeTopology::Classic->value;
            $topology = match (true) {
                $rawTopology instanceof RuntimeTopology => $rawTopology,
                is_string($rawTopology) && $rawTopology !== '' => RuntimeTopology::from($rawTopology),
                default => RuntimeTopology::Classic,
            };

            if (! $app->bound(PipelineHooks::class)) {
                throw new DomainException('operation_pipeline_hooks_unbound');
            }

            return new OperationPipeline(
                $app->make(PipelineHooks::class),
                static function () use ($app): ConnectionInterface {
                    $name = $app->make(ConfigRepository::class)->get('runtime.operation_connection');

                    return $app->make(DatabaseManager::class)->connection(is_string($name) && $name !== '' ? $name : null);
                },
                $app->make(StrictJsonLexicalGuard::class),
                logger: self::logger($app),
                topology: $topology,
            );
        });
    }

    private static function logger(Application $app): ?LoggerInterface
    {
        if (! $app->bound(LoggerInterface::class) && ! $app->bound('log')) {
            return null;
        }

        return $app->make(LoggerInterface::class);
    }
}
