<?php

declare(strict_types=1);

namespace Flex\Setup\Schema;

use Composer\InstalledVersions;
use Flex\Schema\Analysis\MigrationTableNames;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaComposition;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Enums\ModuleJournal;
use Flex\Schema\Exceptions\SchemaException;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Execution\ApplySchema;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Execution\PlanSchema;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\InstallFailure;
use Flex\Setup\Release\ReleaseProfile;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Single host CLI entry point for schema planning, read-only comparison, and transactional application.
 * Binds profile, composer.lock digest, trusted package roots, set metadata, and expected catalog baselines
 * to the verified ProfileBootPlan before any DDL runs.
 */
final class SetupSchemaCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:schema
        {--mode=compare : Execution mode: plan | compare | apply}
        {--profile= : Profile name (defaults to verified ProfileBootPlan profile)}
        {--connection=pgsql : Target physical database connection}
        {--database= : Expected PostgreSQL current_database() name}
        {--schema=public : Expected PostgreSQL current_schema() name}
        {--map= : Path to the approved schema map (defaults to bootstrap/schema-map.json)}
        {--previous-map= : Path to verified prior-release schema-map.json for upgrade checks}
        {--previous-map-sha256= : Expected SHA-256 digest of --previous-map}
        {--sets= : Comma-separated SchemaSet IDs (defaults to approved map for connection)}
        {--release=t02 : Release identifier}
        {--json : Emit machine-readable JSON}';

    #[\Override]
    protected $aliases = ['flexcms:schema'];

    #[\Override]
    protected $description = 'Single host schema coordinator (plan, compare, apply) over verified Packman SchemaSets.';

    public function handle(
        SchemaSets $sets,
        SchemaMigrator $migrator,
        DatabaseManager $db,
        Repository $config,
        MigrationTableNames $tables,
    ): int {
        $modeOpt = $this->option('mode');
        $mode = is_string($modeOpt) ? $modeOpt : '';
        if (! in_array($mode, ['plan', 'compare', 'apply'], true)) {
            return $this->emitError('invalid_mode', "Invalid mode '{$mode}'. Expected plan, compare, or apply.");
        }

        if (! $this->laravel->bound(ProfileRuntimeContext::class)) {
            return $this->emitError('missing_boot_plan', 'Verified ProfileRuntimeContext is not bound in the host application.');
        }

        try {
            $bootPlan = $this->laravel->make(ProfileRuntimeContext::class);
            $bootPlan->assertConsistent();
        } catch (InstallFailure $failure) {
            return $this->emitError($failure->getMessage(), 'The release profile cannot be used by this host.');
        }

        $profileOpt = $this->option('profile');
        $requestedProfile = is_string($profileOpt) ? trim($profileOpt) : '';
        $profile = $requestedProfile !== '' ? $requestedProfile : $bootPlan->profile();
        if ($profile !== $bootPlan->profile()) {
            return $this->emitError(
                'profile_mismatch',
                "Requested profile '{$profile}' does not match booted ProfileRuntimeContext '{$bootPlan->profile()}'.",
                ['requested' => $profile, 'booted' => $bootPlan->profile()],
            );
        }

        $connOpt = $this->option('connection');
        $connection = is_string($connOpt) && $connOpt !== '' ? $connOpt : 'pgsql';
        $dbOpt = $this->option('database');
        $database = is_string($dbOpt) && $dbOpt !== '' ? $dbOpt : $db->connection($connection)->getDatabaseName();
        $schemaOpt = $this->option('schema');
        $schemaName = is_string($schemaOpt) && $schemaOpt !== '' ? $schemaOpt : 'public';
        $mapOpt = $this->option('map');
        $mapPath = is_string($mapOpt) && $mapOpt !== '' ? $mapOpt : $this->laravel->bootstrapPath(ReleaseProfile::SCHEMA_MAP_FILE);

        if (! is_file($mapPath)) {
            return $this->emitError('missing_schema_map', "Schema map file not found: {$mapPath}", ['map' => $mapPath]);
        }

        // Verify schema-map.json SHA-256 against the cryptographically pinned boot manifest BEFORE decoding (T02-R1-04).
        if ($bootPlan->schemaMap() === '') {
            return $this->emitError(
                'missing_schema_map_digest',
                'Verified ProfileRuntimeContext does not pin a schemaMap SHA-256 digest.',
                ['profile' => $profile],
            );
        }
        $mapBytes = file_get_contents($mapPath);
        if ($mapBytes === false) {
            return $this->emitError('missing_schema_map', "Unable to read schema map file: {$mapPath}", ['map' => $mapPath]);
        }
        $diskMapSha = hash('sha256', $mapBytes);
        if (! hash_equals($bootPlan->schemaMap(), $diskMapSha)) {
            return $this->emitError(
                'schema_map_mismatch',
                "Schema map '{$mapPath}' SHA-256 does not match verified ProfileRuntimeContext schemaMap digest.",
                ['map' => $mapPath, 'expected' => $bootPlan->schemaMap(), 'actual' => $diskMapSha],
            );
        }

        /** @var array<string, mixed> $map */
        $map = json_decode($mapBytes, true, flags: JSON_THROW_ON_ERROR);
        $profileSpec = $map['profiles'][$profile] ?? null;
        if (! is_array($profileSpec)) {
            return $this->emitError('unknown_profile', "Profile '{$profile}' is not declared in {$mapPath}", ['profile' => $profile]);
        }

        // Verify schema-map lockSha256 matches verified boot profile lock (and composer.lock on disk).
        $mapLock = (string) ($profileSpec['lockSha256'] ?? '');
        if ($mapLock === '' || ! hash_equals($bootPlan->lock(), $mapLock)) {
            return $this->emitError(
                'lock_mismatch',
                "Schema map lockSha256 '{$mapLock}' does not match booted profile lock '{$bootPlan->lock()}'.",
                ['profile' => $profile, 'bootLock' => $bootPlan->lock(), 'mapLock' => $mapLock],
            );
        }
        $lockFile = $this->laravel->basePath('composer.lock');
        if (is_file($lockFile)) {
            $diskLock = hash_file('sha256', $lockFile);
            if ($diskLock === false || ! hash_equals($bootPlan->lock(), $diskLock)) {
                return $this->emitError(
                    'lock_mismatch',
                    'composer.lock on disk does not match verified ProfileRuntimeContext lock.',
                    ['bootLock' => $bootPlan->lock(), 'diskLock' => $diskLock],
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
        $setsOpt = $this->option('sets');
        $rawSets = is_string($setsOpt) ? trim($setsOpt) : '';
        $selectedSetIds = $rawSets === ''
            ? $allowedSetIds
            : array_values(array_filter(array_map(trim(...), explode(',', $rawSets)), static fn (string $v): bool => $v !== ''));

        /** @var array<string, string> $ownerPrefixes */
        $ownerPrefixes = $profileSpec['ownerPrefixes'] ?? [];
        /** @var array<string, list<string>> $packageTablePrefixes */
        $packageTablePrefixes = $profileSpec['packageTablePrefixes'] ?? [];
        /** @var array<string, string> $frozenHashes */
        $frozenHashes = $connSpec['migrationHashes'] ?? [];
        /** @var array<string, array<string, mixed>> $expectedSets */
        $expectedSets = is_array($profileSpec['sets'] ?? null) ? $profileSpec['sets'] : [];

        // Bind trusted package roots directly from Composer InstalledVersions with realpath containment (fail-closed).
        $basePath = $this->laravel->basePath();
        $schemaModules = $bootPlan->schemaModules();
        $trustedRoots = [];
        $candidatePackages = ['flexcms/setup', 'flexcms/trust', 'flexcms/system', 'flexcms/identity'];
        foreach ($expectedSets as $setSpec) {
            if (isset($setSpec['package']) && is_string($setSpec['package'])) {
                $candidatePackages[] = $setSpec['package'];
            }
        }
        foreach (array_values(array_unique($candidatePackages)) as $pkg) {
            $resolvedRoot = self::resolveTrustedPackageRoot($pkg, $basePath, $schemaModules);
            if ($resolvedRoot === null) {
                return $this->emitError(
                    'untrusted_path',
                    "Unable to resolve a verified package root inside application base path for '{$pkg}'.",
                    ['package' => $pkg],
                );
            }
            $trustedRoots[$pkg] = $resolvedRoot;
        }

        try {
            if ($connKey === 'app') {
                /** @var array<string, array{version: int, deltaDigest: string, files: array<string, string>}> $modules */
                $modules = is_array($profileSpec['schemaModules'] ?? null) ? $profileSpec['schemaModules'] : [];
                if (array_map(static fn (array $module): int => $module['version'], $modules) !== $bootPlan->schemaModules()) {
                    throw new SchemaPlanException('set_metadata_mismatch', 'Release modules differ from the verified boot plan.');
                }
                if ($modules !== []) {
                    SchemaCatalogSnapshot::core($map, $profile);
                    SchemaComposition::verifyFiles($modules, $basePath);
                }
            }

            // Optionally bind verified previous-release migration SHA-256 hashes & catalog baseline for upgrades (T02-R1-04 / T02-R1-07).
            $previousCatalog = null;
            $prevMapOpt = $this->option('previous-map');
            $prevMapPath = is_string($prevMapOpt) ? trim($prevMapOpt) : '';
            $prevMapShaOpt = $this->option('previous-map-sha256');
            $prevMapExpectedSha = is_string($prevMapShaOpt) ? trim($prevMapShaOpt) : '';
            if ($prevMapPath !== '' || $prevMapExpectedSha !== '') {
                if ($prevMapPath === '' || $prevMapExpectedSha === '') {
                    return $this->emitError(
                        'missing_previous_map_digest',
                        'Both --previous-map and --previous-map-sha256 must be provided together.',
                        ['previousMap' => $prevMapPath],
                    );
                }
                if (! is_file($prevMapPath)) {
                    return $this->emitError(
                        'missing_previous_schema_map',
                        "Previous release schema map not found: {$prevMapPath}",
                        ['previousMap' => $prevMapPath],
                    );
                }
                $prevBytes = file_get_contents($prevMapPath);
                $actualPrevSha = $prevBytes === false ? false : hash('sha256', $prevBytes);
                if ($actualPrevSha === false || ! hash_equals($prevMapExpectedSha, $actualPrevSha)) {
                    return $this->emitError(
                        'previous_schema_map_mismatch',
                        "Previous release schema map '{$prevMapPath}' SHA-256 does not match --previous-map-sha256.",
                        ['previousMap' => $prevMapPath, 'expected' => $prevMapExpectedSha, 'actual' => $actualPrevSha],
                    );
                }

                /** @var array<string, mixed> $prevMap */
                $prevMap = json_decode($prevBytes, true, flags: JSON_THROW_ON_ERROR);
                $prevProfileSpec = $prevMap['profiles'][$profile] ?? null;
                $prevConnSpec = is_array($prevProfileSpec) ? ($prevProfileSpec['connections'][$connKey] ?? null) : null;
                if (! is_array($prevConnSpec)) {
                    return $this->emitError(
                        'unknown_previous_profile',
                        "Previous schema map does not declare profile '{$profile}' connection '{$connKey}'.",
                        ['profile' => $profile, 'connection' => $connKey],
                    );
                }

                /** @var array<string, string> $prevHashes */
                $prevHashes = is_array($prevConnSpec['migrationHashes'] ?? null) ? $prevConnSpec['migrationHashes'] : [];
                foreach ($prevHashes as $prevMigName => $prevMigSha) {
                    $frozenHashes[$prevMigName] = $prevMigSha;
                }

                $prevBaselines = is_array($prevMap['catalogBaselines'] ?? null) ? $prevMap['catalogBaselines'] : [];
                $prevExpectedRef = $prevConnSpec['expectedCatalog'] ?? null;
                $rawPrev = is_array($prevExpectedRef)
                    ? $prevExpectedRef
                    : (is_string($prevExpectedRef) && is_array($prevBaselines[$prevExpectedRef] ?? null) ? $prevBaselines[$prevExpectedRef] : null);
                if ($rawPrev === null) {
                    return $this->emitError(
                        'previous_baseline_missing',
                        "Previous schema map does not contain a verified expectedCatalog for '{$profile}/{$connKey}'.",
                        ['profile' => $profile, 'connection' => $connKey],
                    );
                }
                if (! isset($rawPrev['journal']) && $prevHashes !== []) {
                    $prevNames = array_keys($prevHashes);
                    sort($prevNames, SORT_STRING);
                    $rawPrev['journal'] = array_map(
                        static fn (string $m): array => ['migration' => $m, 'batch' => 1],
                        $prevNames,
                    );
                }
                /** @var array<string, mixed> $prevRaw */
                $prevRaw = $rawPrev;
                if (! is_string($prevExpectedRef)) {
                    $previousCatalog = SchemaCatalogSnapshot::fromNormalizedArray($prevRaw, $connection, $database, $schemaName);
                } else {
                    $previousCatalog = SchemaCatalogSnapshot::pinned($prevRaw, $prevExpectedRef, $connection, $database, $schemaName);
                }
            }

            // Load verified expectedCatalog and intermediate group catalogs from schema-map.json (T02-R1-01).
            $expectedCatalog = null;
            $intermediateCatalogs = [];

            $catalogBaselines = is_array($map['catalogBaselines'] ?? null) ? $map['catalogBaselines'] : [];
            $resolveCatalog = static function (mixed $entry) use ($catalogBaselines, $connection, $database, $schemaName): ?SchemaCatalogSnapshot {
                if (is_array($entry)) {
                    /** @var array<string, mixed> $entry */
                    return SchemaCatalogSnapshot::fromNormalizedArray($entry, $connection, $database, $schemaName);
                }
                if (is_string($entry) && is_array($catalogBaselines[$entry] ?? null)) {
                    return SchemaCatalogSnapshot::pinned($catalogBaselines[$entry], $entry, $connection, $database, $schemaName);
                }

                return null;
            };

            foreach ($connSpec['intermediateCatalogs'] ?? [] as $prefixKey => $rawRef) {
                $snapshot = $resolveCatalog($rawRef);
                if (is_string($prefixKey) && $snapshot instanceof SchemaCatalogSnapshot) {
                    $intermediateCatalogs[$prefixKey] = $snapshot;
                }
            }

            $expandedSelected = $this->expandSelectedSets($selectedSetIds, $expectedSets);
            $sortedSelected = $expandedSelected;
            sort($sortedSelected, SORT_STRING);
            $sortedAllowed = array_values(array_unique($allowedSetIds));
            sort($sortedAllowed, SORT_STRING);

            if ($sortedSelected === $sortedAllowed) {
                $expectedCatalog = $resolveCatalog($connSpec['expectedCatalog'] ?? null);
            } else {
                $subsetMigrations = [];
                $allMapped = $expandedSelected !== [];
                foreach ($expandedSelected as $sid) {
                    $migs = $expectedSets[$sid]['migrations'] ?? null;
                    if (! is_array($migs)) {
                        $allMapped = false;
                        break;
                    }
                    foreach ($migs as $m) {
                        if (is_array($m) && isset($m['migration']) && is_string($m['migration'])) {
                            $subsetMigrations[] = $m['migration'];
                        }
                    }
                }
                if ($allMapped && $subsetMigrations !== []) {
                    $subsetMigrations = array_values(array_unique($subsetMigrations));
                    sort($subsetMigrations, SORT_STRING);
                    $subsetKey = hash('sha256', json_encode($subsetMigrations, JSON_THROW_ON_ERROR));
                    if (isset($intermediateCatalogs[$subsetKey])) {
                        $expectedCatalog = $intermediateCatalogs[$subsetKey];
                    }
                }
            }

            $releaseOpt = $this->option('release');
            $releaseId = is_string($releaseOpt) && $releaseOpt !== '' ? $releaseOpt : 't02';
            $policy = new SchemaPolicy(
                releaseId: $releaseId,
                profile: $profile,
                expectedDatabase: $database,
                allowedSetIds: $allowedSetIds,
                trustedRoots: $trustedRoots,
                ownerPrefixes: $ownerPrefixes,
                frozenMigrationHashes: $frozenHashes,
                packageTablePrefixes: $packageTablePrefixes,
                expectedCatalog: $expectedCatalog,
                previousCatalog: $previousCatalog,
                schemaName: $schemaName,
                expectedSets: $expectedSets,
                intermediateCatalogs: $intermediateCatalogs,
            );

            $planner = new PlanSchema(
                sets: $sets,
                config: $config,
                migrator: $this->laravel->make('migrator'),
                policy: $policy,
                tables: $tables,
                moduleBoundaryAvailable: $this->laravel->bound(ModuleMigrationBoundary::class),
            );
            $comparer = new CompareSchema($db, $migrator);

            $plan = $planner->handle($selectedSetIds, $connection);
            if ($mode === 'plan' && ! $plan->expectedCatalog instanceof SchemaCatalogSnapshot) {
                return $this->emitError(
                    'baseline_missing',
                    "Selected SchemaSet subset for '{$profile}/{$connKey}' has no verified catalog baseline in approved schema map.",
                    ['profile' => $profile, 'connection' => $connection, 'selectedSets' => $selectedSetIds],
                );
            }
            $asJson = $this->option('json') === true;
            if ($asJson) {
                $this->laravel->make('migrator')->setOutput(new NullOutput);
            }
            $output = match ($mode) {
                'plan' => $plan->toArray(),
                'compare' => $comparer->handle($plan)->toArray(),
                'apply' => (new ApplySchema($db, $migrator, $comparer))->handle($plan)->toArray(),
            };
        } catch (SchemaException $e) {
            return $this->emitError($e->errorCode, $e->getMessage(), $e->context);
        }

        if ($asJson) {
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

    /**
     * Expands selected SchemaSet IDs with their declared prerequisites (and implicit module prerequisite)
     * according to the verified schema map so subset baseline lookup matches PlanSchema expansion.
     *
     * @param  list<string>  $selectedSetIds
     * @param  array<string, array<string, mixed>>  $expectedSets
     * @return list<string>
     */
    private function expandSelectedSets(array $selectedSetIds, array $expectedSets): array
    {
        $seen = [];
        $queue = array_values(array_unique($selectedSetIds));
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $spec = $expectedSets[$id] ?? null;
            if (! is_array($spec)) {
                continue;
            }
            $deps = is_array($spec['prerequisiteSets'] ?? null) ? $spec['prerequisiteSets'] : [];
            if (($spec['lifecycle'] ?? null) === SchemaLifecycle::Module->value && is_string($spec['scope'] ?? null)) {
                $scope = SchemaScope::tryFrom($spec['scope']);
                if ($scope !== null && ($journal = ModuleJournal::prerequisite($scope)) !== null) {
                    $deps[] = $journal;
                }
            }
            foreach ($deps as $depId) {
                if (is_string($depId) && ! isset($seen[$depId])) {
                    $queue[] = $depId;
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * Resolves a verified package root strictly contained within `$basePath`.
     * Returns `null` (fail-closed) when the package is unknown, uninstalled, or escapes `$basePath`.
     *
     * @param  array<string, int>  $schemaModules
     */
    public static function resolveTrustedPackageRoot(string $package, string $basePath, array $schemaModules = []): ?string
    {
        $realBase = realpath($basePath);
        if ($realBase === false || $package === '') {
            return null;
        }

        if (isset($schemaModules[$package])) {
            $candidate = $basePath.'/'.SchemaComposition::directory($package);
        } elseif (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package)) {
            $candidate = InstalledVersions::getInstallPath($package);
        } elseif (str_starts_with($package, 'flexcms/')) {
            $short = substr($package, strlen('flexcms/'));
            if (preg_match('/^[a-z0-9-]+$/', $short) !== 1) {
                return null;
            }
            $candidate = null;
            foreach (['core', 'packages'] as $group) {
                $dir = $basePath.'/'.$group.'/'.$short;
                if (is_file($dir.'/composer.json')) {
                    $candidate = $dir;
                    break;
                }
            }
        } else {
            return null;
        }

        if (! is_string($candidate) || $candidate === '') {
            return null;
        }

        $realCandidate = realpath($candidate);
        if ($realCandidate === false) {
            return null;
        }

        $basePrefix = rtrim($realBase, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if ($realCandidate !== $realBase && ! str_starts_with($realCandidate, $basePrefix)) {
            return null;
        }

        return $realCandidate;
    }

    /** @param array<string, mixed> $context */
    private function emitError(string $errorCode, string $message, array $context = []): int
    {
        $payload = ['error' => $errorCode, 'message' => $message, 'context' => $context];
        if ($this->option('json') === true) {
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
