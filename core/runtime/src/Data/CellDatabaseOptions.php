<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

use Flex\Runtime\Enums\PostgresSslMode;
use InvalidArgumentException;

/** Host policy for provisioned cell processes. Only a migration process needs a direct endpoint. */
final readonly class CellDatabaseOptions
{
    public function __construct(
        public PostgresEndpoint $tenant,
        public PostgresEndpoint $control,
        public ?PostgresEndpoint $central = null,
        public ?PostgresEndpoint $direct = null,
        public PostgresSslMode $sslMode = PostgresSslMode::VerifyFull,
        public ?string $sslRootCertificate = null,
        public int $connectTimeoutSeconds = 5,
    ) {
        if ($connectTimeoutSeconds < 1 || $connectTimeoutSeconds > 65_535) {
            throw new InvalidArgumentException('The PostgreSQL connection timeout must be a positive number of seconds up to 65535.');
        }
        if ($direct !== null && $direct->database !== $tenant->database) {
            throw new InvalidArgumentException('The direct migration endpoint must point at the configured tenant database.');
        }
    }
}
