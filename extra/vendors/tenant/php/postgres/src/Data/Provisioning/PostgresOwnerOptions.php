<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Provisioning;

use Illuminate\Database\Connectors\ConnectionFactory;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Postgres\Contracts\Provisioning\ProvisioningClaim;
use Tenant\Postgres\Contracts\Provisioning\TemplateIntegrityVerifier;
use Tenant\Postgres\Enums\CloneStrategy;

/** Validated optional knobs and SPI overrides for PostgresFactory::owner(). */
#[Api(since: '1.0')]
final readonly class PostgresOwnerOptions
{
    public function __construct(
        public ?ProvisioningClaim $claim = null,
        public ?TemplateIntegrityVerifier $templateIntegrity = null,
        public ?ConnectionFactory $connectionFactory = null,
        public CloneStrategy $cloneStrategy = CloneStrategy::WalLog,
        public int $maxClaimAttempts = 3,
        public ?int $connectTimeoutSeconds = null,
        public ?int $lockTimeoutMs = null,
        public ?int $statementTimeoutMs = null,
        public bool $forceDropOnDelete = false,
    ) {
        if ($maxClaimAttempts < 1 || $maxClaimAttempts > 20) {
            throw new InvalidArgumentException('maxClaimAttempts must be between 1 and 20.');
        }
        if ($connectTimeoutSeconds !== null && $connectTimeoutSeconds < 1) {
            throw new InvalidArgumentException('connectTimeoutSeconds must be at least 1.');
        }
        if ($lockTimeoutMs !== null && $lockTimeoutMs < 1) {
            throw new InvalidArgumentException('lockTimeoutMs must be at least 1.');
        }
        if ($statementTimeoutMs !== null && $statementTimeoutMs < 1) {
            throw new InvalidArgumentException('statementTimeoutMs must be at least 1.');
        }
    }
}
