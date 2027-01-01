<?php

declare(strict_types=1);

namespace Flex\Access\Laravel;

use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Override;

/**
 * Stateless authentication carrier wrapping a bearer-authenticated AiAgent principal.
 */
final readonly class AgentPrincipalIdentity implements Authenticatable, Principal
{
    public function __construct(
        public AccessPrincipal $principal,
    ) {
        if ($principal->kind !== PrincipalKind::AiAgent) {
            throw new InvalidArgumentException('AgentPrincipalIdentity requires an AiAgent principal.');
        }
    }

    #[Override]
    public function principalType(): PrincipalType
    {
        return $this->principal->principalType();
    }

    #[Override]
    public function principalId(): string
    {
        return $this->principal->principalId();
    }

    #[Override]
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    #[Override]
    public function getAuthIdentifier(): string
    {
        return $this->principal->id;
    }

    #[Override]
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    #[Override]
    public function getAuthPassword(): string
    {
        return '';
    }

    #[Override]
    public function getRememberToken(): ?string
    {
        return null;
    }

    #[Override]
    public function setRememberToken(mixed $value): void
    {
        // Stateless bearer token principal has no remember-me session.
    }

    #[Override]
    public function getRememberTokenName(): string
    {
        return '';
    }
}
