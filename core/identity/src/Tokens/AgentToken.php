<?php

declare(strict_types=1);

namespace Flex\Identity\Tokens;

use DateTimeImmutable;

final readonly class AgentToken
{
    /**
     * @param  list<string>  $abilities
     */
    public function __construct(
        public string $id,
        public string $installationId,
        public string $userId,
        public string $agentClientId,
        public string $name,
        public array $abilities,
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $revokedAt = null,
    ) {}
}
