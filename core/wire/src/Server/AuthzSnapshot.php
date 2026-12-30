<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use InvalidArgumentException;

final readonly class AuthzSnapshot
{
    public function __construct(
        public int $policyEpoch,
        public int $activeRoleVersion,
        public int $accessEpoch,
        public int $orgEpoch,
    ) {
        if ($policyEpoch < 1 || min($activeRoleVersion, $accessEpoch, $orgEpoch) < 0) {
            throw new InvalidArgumentException('Invalid Wire authorization snapshot.');
        }
    }
}
