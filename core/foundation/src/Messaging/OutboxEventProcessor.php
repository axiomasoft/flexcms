<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging;

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\EventConsumerDescriptor;
use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Outbox\Classic\ClassicDispatchResult;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use UnexpectedValueException;

/**
 * Resolves all subscribed outbox event consumers for claimed rows and runs each
 * consumer inside the event's reconstructed ExecutionContext.
 */
final readonly class OutboxEventProcessor
{
    public function __construct(
        private ClassicOutboxDispatcher $dispatcher,
        private EventConsumerRegistry $consumers,
        private ExecutionContextRunner $contextRunner,
        private ConfiguredInstallation $installation,
        private DataScopeCodec $scopeCodec,
        private Container $container,
        private ModuleStateStore $moduleStates,
    ) {}

    public function processOnce(
        ConnectionInterface $db,
        string $workerId,
        int $limit = 50,
        int $leaseSeconds = ClassicOutboxDriver::DEFAULT_LEASE_SECONDS,
        ?int $backoffSeconds = null,
    ): ClassicDispatchResult {
        return $this->dispatcher->dispatch(
            db: $db,
            workerId: $workerId,
            resolveConsumers: $this->resolveConsumers(...),
            limit: $limit,
            leaseSeconds: $leaseSeconds,
            backoffSeconds: $backoffSeconds,
        );
    }

    /**
     * @return array<string, \Closure(ClassicOutboxEvent): void>
     */
    private function resolveConsumers(ClassicOutboxEvent $event): array
    {
        $version = self::resolveEventVersion($event);
        $descriptors = array_values(array_filter(
            $this->consumers->forEvent($event->eventType, $version),
            fn (EventConsumerDescriptor $descriptor): bool => $this->moduleStates->isModuleActive($descriptor->module),
        ));
        if ($descriptors === []) {
            return [];
        }

        $ctx = $this->reconstructExecutionContext($event);
        $handlers = [];

        foreach ($descriptors as $descriptor) {
            if (
                ! class_exists($descriptor->handler)
                || ($descriptor->payload === null && ! is_a($descriptor->handler, OutboxEventConsumer::class, true))
                || ($descriptor->payload !== null && ! class_exists($descriptor->payload))
            ) {
                throw new UnexpectedValueException(sprintf(
                    'Incompatible outbox consumer descriptor "%s" (event "%s") in module "%s". Recompile flex-modules.php.',
                    $descriptor->handler,
                    $descriptor->event,
                    $descriptor->module,
                ));
            }
            $handlers[$descriptor->consumer] = function (ClassicOutboxEvent $claimed) use ($descriptor, $ctx): void {
                $consumer = $this->container->make($descriptor->handler);
                $typed = $descriptor->payload === null ? null : StoredEvent::restore($descriptor->payload, $claimed->payload);
                $call = [$consumer, $typed === null ? 'consume' : 'handle'];
                if (! is_callable($call) || ($typed === null && ! $consumer instanceof OutboxEventConsumer)) {
                    throw new InvalidArgumentException(sprintf(
                        'Outbox consumer "%s" must implement %s or declare a typed handle().',
                        $descriptor->handler,
                        OutboxEventConsumer::class,
                    ));
                }

                $this->contextRunner->run(
                    $ctx,
                    new Purpose('events:consume'),
                    static function (ExecutionContext $active) use ($call, $typed, $claimed): void {
                        $call($active, $typed ?? $claimed);
                    },
                );
            };
        }

        return $handlers;
    }

    private static function resolveEventVersion(ClassicOutboxEvent $event): int
    {
        $rawVersion = $event->payload['_eventVersion'] ?? null;
        if (is_int($rawVersion) && $rawVersion >= 1) {
            return $rawVersion;
        }

        $meta = $event->payload['_messaging'] ?? null;
        if (is_array($meta) && is_int($meta['contract_version'] ?? null) && $meta['contract_version'] >= 1) {
            return $meta['contract_version'];
        }

        return 1;
    }

    private function reconstructExecutionContext(ClassicOutboxEvent $event): ExecutionContext
    {
        $rawContext = $event->payload['_context'] ?? null;
        if (is_array($rawContext)) {
            /** @var array<string, mixed> $rawContext */
            $ctx = ExecutionContext::fromScalarProjection($rawContext);
            $rawEpoch = $ctx->restoreEpoch;
            $this->assertConsistentContext($event, $ctx, $rawEpoch);
            if ($this->installation->isInstalled() && $ctx->restoreEpoch !== $this->installation->restoreEpoch) {
                return new ExecutionContext(
                    installationId: $ctx->installationId,
                    tenantId: $ctx->tenantId,
                    isolationMode: $ctx->isolationMode,
                    scope: $ctx->scope,
                    locale: $ctx->locale,
                    channel: $ctx->channel,
                    restoreEpoch: $this->installation->restoreEpoch,
                    appId: $ctx->appId,
                );
            }

            return $ctx;
        }

        $meta = $event->payload['_messaging'] ?? null;
        if (is_array($meta) && is_array($meta['scope'] ?? null)) {
            /** @var array<string, scalar|null> $encodedScope */
            $encodedScope = $meta['scope'];
            $scope = $this->scopeCodec->decode($encodedScope);
            $installationId = $this->installation->isInstalled() ? $this->installation->installationId : $scope->deploymentId;
            $rawEpoch = $scope->restoreEpoch;
            $restoreEpoch = $this->installation->isInstalled() ? $this->installation->restoreEpoch : $rawEpoch;
            $appId = $this->installation->appId ?? ExecutionContext::defaultAppIdForInstallation($installationId);
            $scopeId = $scope->workspaceId !== null && $scope->workspaceId !== '' ? $scope->workspaceId : $event->scopeId;

            $ctx = new ExecutionContext(
                installationId: $installationId,
                tenantId: $scope->accountId,
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension($scope->accountId, $event->scopeType, $scopeId),
                locale: 'en',
                channel: 'worker',
                restoreEpoch: $rawEpoch,
                appId: $appId,
            );
            $this->assertConsistentContext($event, $ctx, $rawEpoch);

            return $restoreEpoch === $rawEpoch ? $ctx : new ExecutionContext(
                installationId: $ctx->installationId,
                tenantId: $ctx->tenantId,
                isolationMode: $ctx->isolationMode,
                scope: $ctx->scope,
                locale: $ctx->locale,
                channel: $ctx->channel,
                restoreEpoch: $restoreEpoch,
                appId: $ctx->appId,
            );
        }

        $payloadInstall = $event->payload['installationId'] ?? null;
        $installationId = $this->installation->isInstalled()
            ? $this->installation->installationId
            : (is_string($payloadInstall) && $payloadInstall !== '' ? $payloadInstall : $event->installationId);

        $payloadEpoch = $event->payload['restoreEpoch'] ?? null;
        $rawEpoch = is_string($payloadEpoch) && preg_match('/\A[0-9a-f]{64}\z/D', $payloadEpoch) === 1
            ? $payloadEpoch
            : ($this->installation->isInstalled() ? $this->installation->restoreEpoch : ConfiguredInstallation::INITIAL_EPOCH);
        $restoreEpoch = $this->installation->isInstalled() ? $this->installation->restoreEpoch : $rawEpoch;

        $payloadLocale = $event->payload['locale'] ?? null;
        $locale = is_string($payloadLocale) && $payloadLocale !== '' ? $payloadLocale : 'en';

        $appId = $this->installation->appId ?? ExecutionContext::defaultAppIdForInstallation($installationId);

        $ctx = new ExecutionContext(
            installationId: $installationId,
            tenantId: $event->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($event->installationId, $event->scopeType, $event->scopeId),
            locale: $locale,
            channel: 'worker',
            restoreEpoch: $rawEpoch,
            appId: $appId,
        );
        $this->assertConsistentContext($event, $ctx, $rawEpoch);

        return $restoreEpoch === $rawEpoch ? $ctx : new ExecutionContext(
            installationId: $ctx->installationId,
            tenantId: $ctx->tenantId,
            isolationMode: $ctx->isolationMode,
            scope: $ctx->scope,
            locale: $ctx->locale,
            channel: $ctx->channel,
            restoreEpoch: $restoreEpoch,
            appId: $ctx->appId,
        );
    }

    private function assertConsistentContext(ClassicOutboxEvent $event, ExecutionContext $ctx, string $rawEpoch): void
    {
        if ($ctx->scope->scopeType !== $event->scopeType || $ctx->scope->scopeId !== $event->scopeId) {
            throw new UnexpectedValueException('Outbox event context scope does not match event row.');
        }
        if ($ctx->tenantId !== $event->installationId) {
            throw new UnexpectedValueException('Outbox event context tenantId does not match event row.');
        }
        if ($this->installation->isInstalled() && $ctx->installationId !== $this->installation->installationId) {
            throw new UnexpectedValueException('Outbox event context installationId does not match installed installation.');
        }
        if (array_key_exists('siteId', $event->payload) && $event->payload['siteId'] !== $ctx->scope->scopeId) {
            throw new UnexpectedValueException('Outbox event payload siteId does not match context.');
        }
        if (array_key_exists('installationId', $event->payload) && $event->payload['installationId'] !== $ctx->installationId) {
            throw new UnexpectedValueException('Outbox event payload installationId does not match context.');
        }
        if (array_key_exists('restoreEpoch', $event->payload) && $event->payload['restoreEpoch'] !== $rawEpoch) {
            throw new UnexpectedValueException('Outbox event payload restoreEpoch does not match context.');
        }
    }
}
