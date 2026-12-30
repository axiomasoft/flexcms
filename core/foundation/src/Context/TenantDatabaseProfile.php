<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\IsolationMode;
use Tenant\Postgres\RuntimePostgresBindingVerifier;
use Tenant\Postgres\SchemaSearchPath;

final readonly class TenantDatabaseProfile
{
    /**
     * Determines whether core/tenancy should be loaded for the given corex-context config.
     * Single-site and multi-site MUST never load core/tenancy.
     *
     * @param  array<string, mixed>  $contextConfig
     */
    public static function shouldLoadTenancy(array $contextConfig): bool
    {
        $profile = $contextConfig['profile'] ?? 'single_site';
        if (! is_string($profile) || $profile !== 'saas') {
            return false;
        }

        $profiles = $contextConfig['profiles'] ?? null;
        if (! is_array($profiles)) {
            return false;
        }

        $saas = $profiles['saas'] ?? null;
        if (! is_array($saas)) {
            return false;
        }

        return ($saas['tenancy_enabled'] ?? false) === true
            && ($saas['isolation_mode'] ?? null) === IsolationMode::Tenant->value;
    }

    /**
     * Builds a validated PostgreSQL search_path with pg_temp strictly pinned last.
     *
     * @param  list<string>  $extraSchemas
     */
    public function searchPath(string $tenantSchema, array $extraSchemas = ['public']): SchemaSearchPath
    {
        if ($tenantSchema === '' || $tenantSchema === 'pg_temp') {
            throw new InvalidArgumentException('Tenant schema must be a non-empty non-temporary schema identifier.');
        }

        $segments = [$tenantSchema];
        foreach ($extraSchemas as $schema) {
            if ($schema !== $tenantSchema && $schema !== 'pg_temp') {
                $segments[] = $schema;
            }
        }
        $segments[] = 'pg_temp';

        return SchemaSearchPath::from($segments);
    }

    /**
     * Applies the validated search_path to a PostgreSQL PDO or Laravel Connection.
     *
     * @param  list<string>  $extraSchemas
     */
    public function applySearchPath(PDO|Connection $connection, string $tenantSchema, array $extraSchemas = ['public']): SchemaSearchPath
    {
        $path = $this->searchPath($tenantSchema, $extraSchemas);
        $path->apply($connection);

        return $path;
    }

    public function verifyConnection(
        RuntimePostgresBindingVerifier $verifier,
        BindingVerificationInput $input,
        PDO $pdo,
    ): VerifiedBinding {
        return $verifier->verifyConnection($input, $pdo);
    }
}
