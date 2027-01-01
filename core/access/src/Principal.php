<?php

declare(strict_types=1);

namespace Flex\Access;

use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\Contracts\Principal as PrincipalContract;
use Flex\Foundation\Context\Enums\PrincipalType;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;

#[Api(since: '2.0')]
final readonly class Principal implements PrincipalContract
{
    /**
     * @param  list<string>  $abilities
     */
    public function __construct(
        public PrincipalKind $kind,
        public string $id,
        public ?string $tenantId = null,
        public ?string $agentClientId = null,
        public ?string $delegatingUserId = null,
        public array $abilities = [],
    ) {
        self::assertIdentifier($id, 'id');
        if ($tenantId !== null) {
            self::assertIdentifier($tenantId, 'tenantId');
        }

        if ($kind === PrincipalKind::AiAgent) {
            self::assertIdentifier($agentClientId, 'agentClientId');
            self::assertIdentifier($delegatingUserId, 'delegatingUserId');
        } elseif ($agentClientId !== null || $delegatingUserId !== null) {
            throw new InvalidArgumentException('Only AI agents can carry a delegation.');
        }
    }

    private static function assertIdentifier(?string $value, string $field): void
    {
        if ($value === null || $value === '' || $value !== trim($value)) {
            throw new InvalidArgumentException("Principal $field must be non-empty and canonical.");
        }
    }

    #[Override]
    public function principalType(): PrincipalType
    {
        return $this->kind->toPrincipalType();
    }

    #[Override]
    public function principalId(): string
    {
        return $this->id;
    }

    public function hasAbility(string $ability): bool
    {
        if ($this->abilities === []) {
            return $this->kind !== PrincipalKind::ApiKey;
        }

        return in_array('*', $this->abilities, true) || in_array($ability, $this->abilities, true);
    }

    /**
     * @param  list<string>  $abilities
     */
    public static function staff(string $id, ?string $tenantId = null, array $abilities = []): self
    {
        return new self(PrincipalKind::Staff, $id, $tenantId, abilities: $abilities);
    }

    public static function customer(string $id, ?string $tenantId = null): self
    {
        return new self(PrincipalKind::Customer, $id, $tenantId);
    }

    /**
     * @param  list<string>  $abilities
     */
    public static function apiKey(string $id, ?string $tenantId = null, array $abilities = []): self
    {
        return new self(PrincipalKind::ApiKey, $id, $tenantId, abilities: $abilities);
    }

    public static function service(string $id, ?string $tenantId = null): self
    {
        return new self(PrincipalKind::Service, $id, $tenantId);
    }

    public static function system(string $id, ?string $tenantId = null): self
    {
        return self::service($id, $tenantId);
    }

    /**
     * @param  list<string>  $abilities
     */
    public static function aiAgent(
        string $id,
        string $agentClientId,
        string $delegatingUserId,
        ?string $tenantId = null,
        array $abilities = [],
    ): self {
        return new self(
            kind: PrincipalKind::AiAgent,
            id: $id,
            tenantId: $tenantId,
            agentClientId: $agentClientId,
            delegatingUserId: $delegatingUserId,
            abilities: $abilities,
        );
    }

    public function auditIdentity(): string
    {
        if ($this->kind === PrincipalKind::AiAgent) {
            return sprintf('%s@%s', $this->agentClientId, $this->delegatingUserId);
        }

        return sprintf('%s:%s', $this->kind->value, $this->id);
    }
}
