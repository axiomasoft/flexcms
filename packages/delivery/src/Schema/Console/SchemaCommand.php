<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Console;

use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\Exceptions\SchemaException;
use FlexCMS\Delivery\Schema\PlanSchema;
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
 */
final class SchemaCommand extends Command
{
    protected $signature = 'flexcms:schema
        {--mode=compare : Execution mode: plan | compare | apply}
        {--profile=cms : Profile name: cms | store | studio}
        {--connection=pgsql : Target physical database connection}
        {--database= : Expected PostgreSQL current_database() name}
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
            $this->error("Invalid mode '{$mode}'. Expected plan, compare, or apply.");

            return self::FAILURE;
        }

        $profile = (string) $this->option('profile');
        $connection = (string) $this->option('connection');
        $database = (string) ($this->option('database') ?: $db->connection($connection)->getDatabaseName());
        $mapPath = (string) ($this->option('map') ?: base_path('profiles/schema-map.json'));

        if (! is_file($mapPath)) {
            $this->error("Schema map file not found: {$mapPath}");

            return self::FAILURE;
        }

        /** @var array<string, mixed> $map */
        $map = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        $profileSpec = $map['profiles'][$profile] ?? null;
        if (! is_array($profileSpec)) {
            $this->error("Profile '{$profile}' is not declared in {$mapPath}");

            return self::FAILURE;
        }

        $connKey = $connection === 'control' ? 'control' : 'app';
        $connSpec = $profileSpec['connections'][$connKey] ?? null;
        if (! is_array($connSpec)) {
            $this->error("Connection group '{$connKey}' not declared for profile '{$profile}'.");

            return self::FAILURE;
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

        $policy = new SchemaPolicy(
            releaseId: (string) $this->option('release'),
            profile: $profile,
            expectedDatabase: $database,
            allowedSetIds: $allowedSetIds,
            trustedRoots: [],
            ownerPrefixes: $ownerPrefixes,
            frozenMigrationHashes: $frozenHashes,
            packageTablePrefixes: $packageTablePrefixes,
        );

        $planner = new PlanSchema(
            sets: $sets,
            config: $config,
            migrator: $this->laravel->make('migrator'),
            policy: $policy,
            moduleBoundaryAvailable: $this->laravel->bound(ModuleMigrationBoundary::class),
        );
        $comparer = new CompareSchema($db, $migrator);

        try {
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
            $payload = ['error' => $e->errorCode, 'message' => $e->getMessage(), 'context' => $e->context];
            $this->output->writeln(
                json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->output->writeln(
                json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );
        } else {
            $this->info(strtoupper($mode)." OK ({$profile}/{$connection}/{$database}) planDigest={$plan->planDigest}");
        }

        if ($mode === 'compare' && ($output['matches'] ?? false) !== true) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
