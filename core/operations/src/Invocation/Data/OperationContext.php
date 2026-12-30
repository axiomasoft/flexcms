<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Data;

use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Enums\PrincipalType;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Operations\Invocation\Enums\ExecutionMode;
use InvalidArgumentException;

/**
 * Unified transport-neutral operation context (K05).
 * LocalFastRead skips HTTP parsing and idempotency receipts, NEVER authorization.
 */
final readonly class OperationContext
{
    public function __construct(
        public Principal $principal,
        public ScopeDimension $scope,
        public string $locale,
        public string $channel,
        public ExecutionMode $executionMode = ExecutionMode::Full,
        public ?string $clientId = null,
        public ?string $agentClientId = null,
        public ?string $delegatingUserId = null,
    ) {
        if ($locale === '' || $channel === '') {
            throw new InvalidArgumentException('OperationContext locale and channel must be non-empty.');
        }

        if ($this->principalKind() === PrincipalKind::AiAgent) {
            if ($this->resolvedAgentClientId() === null || $this->resolvedDelegatingUserId() === null) {
                throw new InvalidArgumentException('AiAgent OperationContext requires agentClientId and delegatingUserId.');
            }
        }
    }

    public static function full(
        Principal $principal,
        ScopeDimension $scope,
        string $locale,
        string $channel,
        ?string $clientId = null,
        ?string $agentClientId = null,
        ?string $delegatingUserId = null,
    ): self {
        return new self(
            principal: $principal,
            scope: $scope,
            locale: $locale,
            channel: $channel,
            executionMode: ExecutionMode::Full,
            clientId: $clientId,
            agentClientId: $agentClientId,
            delegatingUserId: $delegatingUserId,
        );
    }

    public static function localFastRead(
        Principal $principal,
        ScopeDimension $scope,
        string $locale,
        string $channel,
    ): self {
        return new self(
            principal: $principal,
            scope: $scope,
            locale: $locale,
            channel: $channel,
            executionMode: ExecutionMode::LocalFastRead,
        );
    }

    public function principalKind(): PrincipalKind
    {
        if ($this->principal instanceof AccessPrincipal) {
            return $this->principal->kind;
        }
        if ($this->principal instanceof GuestPrincipal) {
            return PrincipalKind::Guest;
        }

        return match ($this->principal->principalType()) {
            PrincipalType::Agent => PrincipalKind::AiAgent,
            PrincipalType::ApiKey => PrincipalKind::ApiKey,
            PrincipalType::User => PrincipalKind::Staff,
        };
    }

    public function resolvedAgentClientId(): ?string
    {
        if ($this->agentClientId !== null && $this->agentClientId !== '') {
            return $this->agentClientId;
        }
        if ($this->principal instanceof AccessPrincipal && $this->principal->agentClientId !== null && $this->principal->agentClientId !== '') {
            return $this->principal->agentClientId;
        }

        return null;
    }

    public function resolvedDelegatingUserId(): ?string
    {
        if ($this->delegatingUserId !== null && $this->delegatingUserId !== '') {
            return $this->delegatingUserId;
        }
        if ($this->principal instanceof AccessPrincipal && $this->principal->delegatingUserId !== null && $this->principal->delegatingUserId !== '') {
            return $this->principal->delegatingUserId;
        }

        return null;
    }

    public function principalKey(): string
    {
        return sprintf('%s:%s', $this->principalKind()->value, $this->principal->principalId());
    }
}
