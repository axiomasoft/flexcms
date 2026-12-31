<?php

declare(strict_types=1);

namespace AzGuard\Audit\Schema;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Api;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

/**
 * Declares the AzGuard audit log migrations to the Packman schema coordinator.
 */
#[Api(since: '1.0')]
final readonly class AuditSchemaSets implements SchemaSetProvider
{
    public function __construct(
        private ?Repository $config = null,
    ) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: 'axiomasoft/azguard-audit',
                name: 'azguard-audit-log',
                scope: $this->resolveScope(),
                path: dirname(__DIR__, 2).'/database/migrations',
                version: 1,
                drivers: ['pgsql', 'mysql', 'mariadb', 'sqlite'],
                lifecycle: SchemaLifecycle::Module,
            ),
        ];
    }

    private function resolveScope(): SchemaScope
    {
        $auditScope = $this->config?->get('azguard-audit.schema.scope');
        $raw = $auditScope ?? $this->config?->get('azguard.schema.scope', SchemaScope::Central->value) ?? SchemaScope::Central->value;
        $key = $auditScope !== null ? 'azguard-audit.schema.scope' : 'azguard.schema.scope';

        return match ($raw) {
            SchemaScope::Central->value => SchemaScope::Central,
            SchemaScope::Tenant->value => SchemaScope::Tenant,
            default => throw new InvalidConfigurationException($key.' must be central or tenant, got '.get_debug_type($raw).'.'),
        };
    }
}
