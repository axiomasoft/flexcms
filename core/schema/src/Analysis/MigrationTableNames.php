<?php

declare(strict_types=1);

namespace Flex\Schema\Analysis;

use Flex\Schema\Contracts\VendorMigrationResolver;
use Flex\Schema\Exceptions\SchemaPlanException;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Contracts\Config\Repository;

/** Resolve the host's vendor extensions once for a plan, before walking migration files. */
final readonly class MigrationTableNames
{
    /** @var list<VendorMigrationResolver> */
    private array $resolvers;

    private string $vaulterPrefix;

    private string $packmanPrefix;

    /** @param iterable<VendorMigrationResolver> $resolvers */
    public function __construct(
        Repository $host,
        #[Tag(VendorMigrationResolver::class)] iterable $resolvers = [],
    ) {
        $config = $host->all();
        $vaulter = $config['vaulter']['database']['table_prefix'] ?? 'v_';
        $packman = $config['packman']['schema']['table_prefix'] ?? 'pmn_';
        if (! is_string($vaulter) || ! is_string($packman)) {
            throw new SchemaPlanException('invalid_table_prefix', 'Vendor migration table prefixes must be strings.');
        }
        $this->vaulterPrefix = $vaulter;
        $this->packmanPrefix = $packman;
        $this->resolvers = iterator_to_array($resolvers, false);
    }

    public function resolve(string $logical, ?string $extendsClass, bool $hasTablesFalse): string
    {
        if ($extendsClass === null) {
            return $logical;
        }

        // A provider failure must stop the plan. Falling back would describe the wrong table.
        foreach ($this->resolvers as $resolver) {
            if ($resolver->supports($extendsClass)) {
                return $resolver->resolveTableName($logical, $hasTablesFalse);
            }
        }

        $prefix = match ($extendsClass) {
            'VaulterMigration' => $this->vaulterPrefix,
            'PackmanMigration' => $hasTablesFalse ? '' : $this->packmanPrefix,
            default => '',
        };

        return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
    }
}
