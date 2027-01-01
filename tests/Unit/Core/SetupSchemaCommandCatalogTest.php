<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Schema\SetupSchemaCommand;
use Flex\Setup\SetupSchemaSets;
use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class SetupSchemaCommandCatalogTest extends TestCase
{
    private const string MIGRATION = '2026_12_15_000020_create_stp_tables';

    private const array CATALOG = [
        'relations' => ['stp_steps' => ['relkind' => 'r']],
        'indexes' => ['stp_steps' => ['stp_steps_open_ix' => []]],
    ];

    public function test_a_subset_requires_its_exact_intermediate_catalog_even_with_a_valid_full_catalog(): void
    {
        $full = $this->plan(['expectedCatalog' => self::CATALOG], success: true);
        $subset = ['allowedSetIds' => [SetupSchemaSets::TENANT_SET_ID, 'other:tenant'], 'expectedCatalog' => self::CATALOG];
        self::assertSame([
            'error' => 'baseline_missing',
            'message' => "Selected SchemaSet subset for 'cms/app' has no verified catalog baseline in approved schema map.",
            'context' => ['profile' => 'cms', 'connection' => 'pgsql', 'selectedSets' => [SetupSchemaSets::TENANT_SET_ID]],
        ], $this->plan($subset));

        $key = hash('sha256', json_encode([self::MIGRATION], JSON_THROW_ON_ERROR));
        $catalog = SchemaCatalogSnapshot::fromNormalizedArray(self::CATALOG);
        $subset['intermediateCatalogs'] = [$key => $catalog->catalogDigest];
        $subset['expectedCatalog'] = [];
        $partial = $this->plan($subset, baselines: [$catalog->catalogDigest => $catalog->normalizedStructure()], success: true);
        self::assertSame($full['planDigest'], $partial['planDigest']);
    }

    public function test_previous_map_owns_its_pins_and_only_missing_journals_are_reconstructed(): void
    {
        $current = ['expectedCatalog' => self::CATALOG];
        $catalog = SchemaCatalogSnapshot::fromNormalizedArray([]);
        $previous = ['expectedCatalog' => $catalog->catalogDigest, 'migrationHashes' => ['z' => 'ignored', 'a' => 'ignored']];
        $baselines = [$catalog->catalogDigest => $catalog->normalizedStructure()];
        self::assertSame([
            'error' => 'previous_baseline_missing',
            'message' => "Previous schema map does not contain a verified expectedCatalog for 'cms/app'.",
            'context' => ['profile' => 'cms', 'connection' => 'app'],
        ], $this->plan($current, $previous, $baselines));

        $missing = $this->plan($current, $previous, previousBaselines: $baselines);
        self::assertSame('missing_migration_file', $missing['error']);
        self::assertSame(['migration' => 'a'], $missing['context']);
        $previous['expectedCatalog'] = ['journal' => []];
        $this->plan($current, $previous, success: true);
        $previous['migrationHashes'] = [self::MIGRATION => 'changed'];
        self::assertSame('migration_hash_mismatch', $this->plan($current, $previous)['error']);
    }

    public function test_a_string_reference_cannot_silently_become_an_inline_catalog(): void
    {
        $bad = ['expectedCatalog' => 'pin'];
        $baselines = ['pin' => self::CATALOG];
        $error = [
            'error' => 'catalog_baseline_corrupt',
            'message' => "[catalog_baseline_corrupt] Missing catalog section 'columns'.",
            'context' => [],
        ];
        self::assertSame($error, $this->plan($bad, baselines: $baselines));
        self::assertSame($error, $this->plan([], $bad, previousBaselines: $baselines));
        $full = ['expectedCatalog' => self::CATALOG, 'intermediateCatalogs' => ['unused' => 'pin']];
        self::assertSame($error, $this->plan($full, baselines: $baselines));

        $catalog = SchemaCatalogSnapshot::fromNormalizedArray(self::CATALOG);
        $corrupt = $this->plan($bad, baselines: ['pin' => $catalog->normalizedStructure()]);
        self::assertSame('catalog_baseline_corrupt', $corrupt['error']);
        self::assertSame(['declared' => 'pin', 'computed' => $catalog->catalogDigest], $corrupt['context']);
    }

    /**
     * @param  array<string,mixed>  $connection
     * @param  array<string,mixed>  $previous
     * @param  array<string,mixed>  $baselines
     * @param  array<string,mixed>  $previousBaselines
     * @return array<string,mixed>
     */
    private function plan(array $connection, array $previous = [], array $baselines = [], array $previousBaselines = [], bool $success = false): array
    {
        $container = Container::getInstance();
        $path = sys_get_temp_dir().'/flex-schema-'.bin2hex(random_bytes(8));
        try {
            $app = new Application(dirname(__DIR__, 3));
            $app->instance('config', new Repository(['packman' => ['schema' => ['auto_load_migrations' => false]]]));
            $db = $this->createMock(DatabaseManager::class);
            $db->expects(self::never())->method('connection');
            $app->instance('db', $db);
            $migrator = self::createStub(Migrator::class);
            $migrator->method('paths')->willReturn([]);
            $app->instance('migrator', $migrator);
            $app->instance(SchemaMigrator::class, self::createStub(SchemaMigrator::class));
            $set = (new SetupSchemaSets)->sets()[0];
            $sets = self::createStub(SchemaSets::class);
            $sets->method('get')->willReturn($set);
            $app->instance(SchemaSets::class, $sets);
            $lock = hash_file('sha256', $app->basePath('composer.lock'));
            $sha = hash_file('sha256', $set->path.'/'.self::MIGRATION.'.php');
            $profile = [
                'lockSha256' => $lock,
                'ownerPrefixes' => [$set->package => 'stp'],
                'connections' => ['app' => $connection + ['allowedSetIds' => [$set->id()], 'migrationHashes' => [self::MIGRATION => $sha]]],
                'sets' => [$set->id() => [
                    'package' => $set->package, 'name' => $set->name, 'version' => $set->version,
                    'scope' => $set->scope->value, 'lifecycle' => $set->lifecycle->value,
                    'migrations' => [['migration' => self::MIGRATION, 'sha256' => $sha]],
                ]],
            ];
            file_put_contents($path, json_encode(['profiles' => ['cms' => $profile], 'catalogBaselines' => $baselines], JSON_THROW_ON_ERROR));
            $boot = self::createStub(ProfileRuntimeContext::class);
            $boot->method('profile')->willReturn('cms');
            $boot->method('schemaMap')->willReturn(hash_file('sha256', $path));
            $boot->method('lock')->willReturn($lock);
            $app->instance(ProfileRuntimeContext::class, $boot);
            $options = ['--mode' => 'plan', '--database' => 'offline', '--map' => $path, '--sets' => $set->id(), '--json' => true];
            if ($previous !== []) {
                $prior = ['profiles' => ['cms' => ['connections' => ['app' => $previous]]], 'catalogBaselines' => $previousBaselines];
                file_put_contents($path.'.prev', json_encode($prior, JSON_THROW_ON_ERROR));
                $options['--previous-map'] = $path.'.prev';
                $options['--previous-map-sha256'] = hash_file('sha256', $path.'.prev');
            }
            $command = new SetupSchemaCommand;
            $command->setLaravel($app);
            $output = new BufferedOutput;
            $status = $command->run(new ArrayInput($options), $output);
            $json = $output->fetch();
            self::assertSame($success ? Command::SUCCESS : Command::FAILURE, $status, $json);

            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            Container::setInstance($container);
            @unlink($path);
            @unlink($path.'.prev');
        }
    }
}
