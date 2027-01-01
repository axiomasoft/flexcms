<?php

declare(strict_types=1);

namespace Flex\Identity\Tokens;

final readonly class IssuedAgentToken
{
    public function __construct(
        public AgentToken $token,
        public string $plainTextToken,
    ) {}
}
