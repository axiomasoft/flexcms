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
            if ($ctx->scope->scopeType !== $event->scopeType || $ctx->scope->scopeId !== $event->scopeId) {
                throw new UnexpectedValueException('Outbox event _context scope does not match event row.');
            }
            if ($ctx->tenantId !== $event->installationId) {
                throw new UnexpectedValueException('Outbox event _context tenantId does not match event row.');
            }
            if ($this->installation->isInstalled() && $ctx->installationId !== $this->installation->installationId) {
                throw new UnexpectedValueException('Outbox event _context installationId does not match installed installation.');
            }
            if (array_key_exists('siteId', $event->payload) && $event->payload['siteId'] !== $ctx->scope->scopeId) {
                throw new UnexpectedValueException('Outbox event payload siteId does not match _context.');
            }
            if (array_key_exists('installationId', $event->payload) && $event->payload['installationId'] !== $ctx->installationId) {
                throw new UnexpectedValueException('Outbox event payload installationId does not match _context.');
            }
            if (array_key_exists('restoreEpoch', $event->payload) && $event->payload['restoreEpoch'] !== $rawEpoch) {
                throw new UnexpectedValueException('Outbox event payload restoreEpoch does not match _context.');
            }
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
            $restoreEpoch = $this->installation->isInstalled() ? $this->installation->restoreEpoch : $scope->restoreEpoch;
            $appId = $this->installation->appId ?? ExecutionContext::defaultAppIdForInstallation($installationId);
            $scopeId = $scope->workspaceId !== null && $scope->workspaceId !== '' ? $scope->workspaceId : $event->scopeId;

            return new ExecutionContext(
                installationId: $installationId,
                tenantId: $scope->accountId,
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension($scope->accountId, $event->scopeType, $scopeId),
                locale: 'en',
                channel: 'worker',
                restoreEpoch: $restoreEpoch,
                appId: $appId,
            );
        }

        $payloadInstall = $event->payload['installationId'] ?? null;
        $installationId = is_string($payloadInstall) && $payloadInstall !== ''
            ? $payloadInstall
            : ($this->installation->isInstalled() ? $this->installation->installationId : $event->installationId);

        $payloadSite = $event->payload['siteId'] ?? null;
        $scopeId = is_string($payloadSite) && $payloadSite !== '' ? $payloadSite : $event->scopeId;

        $payloadEpoch = $event->payload['restoreEpoch'] ?? null;
        $restoreEpoch = $this->installation->isInstalled()
            ? $this->installation->restoreEpoch
            : (is_string($payloadEpoch) && preg_match('/\A[0-9a-f]{64}\z/D', $payloadEpoch) === 1
                ? $payloadEpoch
                : ConfiguredInstallation::INITIAL_EPOCH);

        $payloadLocale = $event->payload['locale'] ?? null;
        $locale = is_string($payloadLocale) && $payloadLocale !== '' ? $payloadLocale : 'en';
        $appId = $this->installation->appId ?? ExecutionContext::defaultAppIdForInstallation($installationId);

        return new ExecutionContext(
            installationId: $installationId,
            tenantId: $event->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($event->installationId, $event->scopeType, $scopeId),
            locale: $locale,
            channel: 'worker',
            restoreEpoch: $restoreEpoch,
            appId: $appId,
        );
    }
}
