<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Console;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\Exceptions\SchemaException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Single host CLI entry point for schema planning, read-only comparison, and transactional application.
 * Binds profile, composer.lock digest, trusted package roots, set metadata, and expected catalog baselines
 * to the verified ProfileBootPlan before any DDL runs.
 */
final class SchemaCommand extends Command
{
    protected $signature = 'flexcms:schema
        {--mode=compare : Execution mode: plan | compare | apply}
        {--profile= : Profile name (defaults to verified ProfileBootPlan profile)}
        {--connection=pgsql : Target physical database connection}
        {--database= : Expected PostgreSQL current_database() name}
        {--schema=public : Expected PostgreSQL current_schema() name}
        {--map= : Path to approved profiles/schema-map.json}
        {--sets= : Comma-separated SchemaSet IDs (defaults to approved map for connection)}
        {--release=t02 : Release identifier}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Single host schema coordinator (plan, compare, apply) over verified Packman SchemaSets.';

    public function handle(
        SchemaSets $sets,
        SchemaMigrator $migrator,
        DatabaseManager $db,
        Repository $config,
    ): int {
        $mode = (string) $this->option('mode');
        if (! in_array($mode, ['plan', 'compare', 'apply'], true)) {
            return $this->emitError('invalid_mode', "Invalid mode '{$mode}'. Expected plan, compare, or apply.");
        }

        if (! $this->laravel->bound(ProfileBootPlan::class)) {
            return $this->emitError('missing_boot_plan', 'Verified ProfileBootPlan is not bound in the host application.');
        }

        /** @var ProfileBootPlan $bootPlan */
        $bootPlan = $this->laravel->make(ProfileBootPlan::class);

        $requestedProfile = trim((string) $this->option('profile'));
        $profile = $requestedProfile !== '' ? $requestedProfile : $bootPlan->profile;
        if ($profile !== $bootPlan->profile) {
            return $this->emitError(
                'profile_mismatch',
                "Requested profile '{$profile}' does not match booted ProfileBootPlan '{$bootPlan->profile}'.",
                ['requested' => $profile, 'booted' => $bootPlan->profile],
            );
        }

        $connection = (string) $this->option('connection');
        $database = (string) ($this->option('database') ?: $db->connection($connection)->getDatabaseName());
        $schemaName = (string) ($this->option('schema') ?: 'public');
        $mapPath = (string) ($this->option('map') ?: $this->laravel->basePath('profiles/schema-map.json'));

        if (! is_file($mapPath)) {
            return $this->emitError('missing_schema_map', "Schema map file not found: {$mapPath}", ['map' => $mapPath]);
        }

        /** @var array<string, mixed> $map */
        $map = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        $profileSpec = $map['profiles'][$profile] ?? null;
        if (! is_array($profileSpec)) {
            return $this->emitError('unknown_profile', "Profile '{$profile}' is not declared in {$mapPath}", ['profile' => $profile]);
        }

        // Verify schema-map lockSha256 matches verified ProfileBootPlan lock (and composer.lock on disk).
        $mapLock = (string) ($profileSpec['lockSha256'] ?? '');
        if ($mapLock === '' || ! hash_equals($bootPlan->lock, $mapLock)) {
            return $this->emitError(
                'lock_mismatch',
                "Schema map lockSha256 '{$mapLock}' does not match booted profile lock '{$bootPlan->lock}'.",
                ['profile' => $profile, 'bootLock' => $bootPlan->lock, 'mapLock' => $mapLock],
            );
        }
        $lockFile = $this->laravel->basePath('composer.lock');
        if (is_file($lockFile)) {
            $diskLock = hash_file('sha256', $lockFile);
            if ($diskLock === false || ! hash_equals($bootPlan->lock, $diskLock)) {
                return $this->emitError(
                    'lock_mismatch',
                    'composer.lock on disk does not match verified ProfileBootPlan lock.',
                    ['bootLock' => $bootPlan->lock, 'diskLock' => $diskLock],
                );
            }
        }

        $connKey = $connection === 'control' ? 'control' : 'app';
        $connSpec = $profileSpec['connections'][$connKey] ?? null;
        if (! is_array($connSpec)) {
            return $this->emitError('unknown_connection_group', "Connection group '{$connKey}' not declared for profile '{$profile}'.");
        }

        /** @var list<string> $allowedSetIds */
        $allowedSetIds = $connSpec['allowedSetIds'] ?? [];
        $rawSets = trim((string) $this->option('sets'));
        $selectedSetIds = $rawSets === ''
            ? $allowedSetIds
            : array_values(array_filter(array_map('trim', explode(',', $rawSets)), static fn (string $v): bool => $v !== ''));

        /** @var array<string, string> $ownerPrefixes */
        $ownerPrefixes = $profileSpec['ownerPrefixes'] ?? [];
        /** @var array<string, list<string>> $packageTablePrefixes */
        $packageTablePrefixes = $profileSpec['packageTablePrefixes'] ?? [];
        /** @var array<string, string> $frozenHashes */
        $frozenHashes = $connSpec['migrationHashes'] ?? [];
        /** @var array<string, array<string, mixed>> $expectedSets */
        $expectedSets = is_array($profileSpec['sets'] ?? null) ? $profileSpec['sets'] : [];

        // Bind trusted package roots directly from the booted application base path (T02-R1-04).
        $basePath = $this->laravel->basePath();
        $trustedRoots = [
            'flexcms/delivery' => $basePath.'/packages/delivery',
        ];
        foreach ($expectedSets as $setSpec) {
            if (is_array($setSpec) && isset($setSpec['package']) && is_string($setSpec['package'])) {
                $pkg = $setSpec['package'];
                if ($pkg !== 'flexcms/delivery') {
                    $trustedRoots[$pkg] = $basePath.'/vendor/'.$pkg;
                }
            }
        }

        try {
            // Load verified expectedCatalog and intermediate group catalogs from schema-map.json (T02-R1-01).
            $expectedCatalog = null;
            $intermediateCatalogs = [];

            $catalogBaselines = is_array($map['catalogBaselines'] ?? null) ? $map['catalogBaselines'] : [];
            $resolveCatalog = static function (mixed $entry) use ($catalogBaselines): ?array {
                if (is_array($entry)) {
                    return $entry;
                }
                if (is_string($entry) && is_array($catalogBaselines[$entry] ?? null)) {
                    return $catalogBaselines[$entry];
                }

                return null;
            };

            $sortedSelected = array_values(array_unique($selectedSetIds));
            sort($sortedSelected, SORT_STRING);
            $sortedAllowed = array_values(array_unique($allowedSetIds));
            sort($sortedAllowed, SORT_STRING);

            if ($sortedSelected === $sortedAllowed) {
                $rawExpected = $resolveCatalog($connSpec['expectedCatalog'] ?? null);
                if ($rawExpected !== null) {
                    $expectedCatalog = SchemaCatalogSnapshot::fromNormalizedArray(
                        $rawExpected,
                        $connection,
                        $database,
                        $schemaName,
                    );
                }
            }

            if (is_array($connSpec['intermediateCatalogs'] ?? null)) {
                foreach ($connSpec['intermediateCatalogs'] as $prefixKey => $rawRef) {
                    $rawSnap = $resolveCatalog($rawRef);
                    if (is_string($prefixKey) && $rawSnap !== null) {
                        $intermediateCatalogs[$prefixKey] = SchemaCatalogSnapshot::fromNormalizedArray(
                            $rawSnap,
                            $connection,
                            $database,
                            $schemaName,
                        );
                    }
                }
            }

            $policy = new SchemaPolicy(
                releaseId: (string) $this->option('release'),
                profile: $profile,
                expectedDatabase: $database,
                allowedSetIds: $allowedSetIds,
                trustedRoots: $trustedRoots,
                ownerPrefixes: $ownerPrefixes,
                frozenMigrationHashes: $frozenHashes,
                packageTablePrefixes: $packageTablePrefixes,
                expectedCatalog: $expectedCatalog,
                schemaName: $schemaName,
                expectedSets: $expectedSets,
                intermediateCatalogs: $intermediateCatalogs,
            );

            $planner = new PlanSchema(
                sets: $sets,
                config: $config,
                migrator: $this->laravel->make('migrator'),
                policy: $policy,
                moduleBoundaryAvailable: $this->laravel->bound(ModuleMigrationBoundary::class),
            );
            $comparer = new CompareSchema($db, $migrator);

            $plan = $planner->handle($selectedSetIds, $connection);
            if ($this->option('json')) {
                $this->laravel->make('migrator')->setOutput(new NullOutput());
            }
            $output = match ($mode) {
                'plan' => $plan->toArray(),
                'compare' => $comparer->handle($plan)->toArray(),
                'apply' => (new ApplySchema($db, $migrator, $comparer))->handle($plan)->toArray(),
            };
        } catch (SchemaException $e) {
            return $this->emitError($e->errorCode, $e->getMessage(), $e->context);
        }

        if ($this->option('json')) {
            $this->output->writeln(
                json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );
        } elseif ($mode === 'compare' && ($output['matches'] ?? false) !== true) {
            $state = (string) ($output['state'] ?? 'mismatch');
            $this->error("COMPARE MISMATCH ({$profile}/{$connection}/{$database}) state={$state} planDigest={$plan->planDigest}");
        } else {
            $this->info(strtoupper($mode)." OK ({$profile}/{$connection}/{$database}) planDigest={$plan->planDigest}");
        }

        if ($mode === 'compare' && ($output['matches'] ?? false) !== true) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $context */
    private function emitError(string $errorCode, string $message, array $context = []): int
    {
        $payload = ['error' => $errorCode, 'message' => $message, 'context' => $context];
        if ($this->option('json')) {
            $this->output->writeln(
                json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );
        } else {
            $this->error("[{$errorCode}] {$message}");
        }

        return self::FAILURE;
    }
}
