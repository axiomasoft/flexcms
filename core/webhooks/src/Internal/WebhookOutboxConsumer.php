<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\NamedWorkPrincipal;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Packman\Attributes\Internal;

/**
 * Outbox consumer that forwards declared webhook topics into {@see WebhookFanout}.
 * Events without a declared topic or from a previous restore epoch are skipped before claiming an inbox receipt.
 */
#[Internal]
final readonly class WebhookOutboxConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/webhooks:fanout';

    public function __construct(
        private WebhookTopicCatalogue $catalogue,
        private WebhookFanout $fanout,
        private DataScopeCodec $scopes,
        private TenantContextResolver $tenantResolver,
        private DataScopeFactory $scopeFactory,
        private StoredWorkRunner $storedWork,
        private ?NamedWorkPrincipal $namedPrincipal = null,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $version = MessageEnvelopeMapper::eventVersion($event);
        if (! $this->catalogue->has($event->eventType, $version)) {
            return;
        }

        $meta = $event->payload['_messaging'] ?? null;
        $hasEncodedScope = is_array($meta) && array_key_exists('scope', $meta);

        if ($hasEncodedScope) {
            $envelope = MessageEnvelopeMapper::fromOutboxEvent(
                context: $context,
                event: $event,
                scopes: $this->scopes,
                defaultPrincipalId: self::CONSUMER_NAME,
            );
            if (
                $envelope->scope->accountId !== $context->tenantId
                || ($envelope->scope->workspaceId !== null && $envelope->scope->workspaceId !== $context->scope->scopeId)
            ) {
                throw new ScopeContextMismatch('Stored event scope does not match outbox context.');
            }
            $this->storedWork->runStored(
                $envelope->scope,
                $envelope->workProof(),
                fn () => $this->fanout->accept($envelope),
            );

            return;
        }

        $rawContext = is_array($event->payload['_context'] ?? null) ? $event->payload['_context'] : null;
        $eventEpoch = is_string($rawContext['restoreEpoch'] ?? null)
            ? $rawContext['restoreEpoch']
            : (is_string($event->payload['restoreEpoch'] ?? null) ? $event->payload['restoreEpoch'] : null);

        $runFanout = function (TenantContext $tenant) use ($context, $event, $eventEpoch): void {
            $resolvedScope = $this->scopeFactory->forCurrentPrincipal($tenant);
            if ($eventEpoch !== null && ! hash_equals($resolvedScope->restoreEpoch, $eventEpoch)) {
                return;
            }
            $envelope = MessageEnvelopeMapper::fromOutboxEvent(
                context: $context,
                event: $event,
                scopes: $this->scopes,
                defaultPrincipalId: self::CONSUMER_NAME,
                resolvedScope: $resolvedScope,
            );
            $this->fanout->accept($envelope);
        };

        $tenant = $this->tenantResolver->current();
        if ($this->namedPrincipal instanceof NamedWorkPrincipal) {
            $this->namedPrincipal->run($tenant, self::CONSUMER_NAME, static fn () => $runFanout($tenant));

            return;
        }

        $runFanout($tenant);
    }
}
