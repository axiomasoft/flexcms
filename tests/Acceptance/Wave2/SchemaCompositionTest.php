<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\Wave2;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Extensions\Packman\DeclarativeBlockModule;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Release\LocalAutoload;
use FlexStore\Storefront\SchemaSets as StorefrontSchemaSets;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use RuntimeException;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\LegacyV1\LegacyPointV1Client;
use Studio\Pickup\Schema\PickupSchemaSets;
use Studio\Pickup\Schema\StudioSchemaManifest;
use Tests\Feature\Pickup\PickupTestCase;

if (! class_exists(StudioSchemaManifest::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 3).'/packages/studio-pickup/tests/Fixtures/v1-code/LegacyPointV1Client.php';
require_once dirname(__DIR__, 2).'/Feature/Pickup/PickupTestCase.php';

/** Run against the release prepared with --with-schema-modules. */
final class SchemaCompositionTest extends PickupTestCase
{
    private array $prior;

    public function createApplication(): Application
    {
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(self::class);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function bootstrapCoreAndStudioSchema(int $studioVersion = 2): void
    {
        $boot = app(ProfileBootPlan::class);
        self::assertSame(SchemaComposition::CURRENT, $boot->schemaModules);
        $expected = array_keys($boot->modules);
        self::assertSame($expected, array_column(app(ModuleDiscovery::class)->discover(), 'composerName'));
        self::assertSame($expected, array_map(static fn ($module) => $module->composerName, app(ModuleRegistry::class)->all()));
        self::assertSame(DeclarativeBlockModule::class, $boot->modules[HandlerPolicy::MODULE]);

        foreach (['control', 'pgsql'] as $alias) {
            $db = DB::connection($alias);
            self::assertSame(17, (int) $db->scalar("select current_setting('server_version_num')::int / 10000"));
            $this->guard->resetPublicSchema($db, $db->getDatabaseName());
            DB::purge($alias);
        }
        $this->schemaMap = json_decode(file_get_contents($this->repoRoot.'/profiles/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($this->profile === 'store') {
            // Both Pickup releases use the same verified Storefront expansion as prepare.php.
            $card = json_decode(file_get_contents($this->repoRoot.'/packages/storefront/schema-delta.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->schemaMap = StorefrontSchemaSets::extend($this->schemaMap, $card);
        }
        $control = $this->schema('plan', 'control');
        self::assertSame(['flexcms/delivery:scope-control'], $control['groups'][0]['setIds']);
        $this->schema('apply', 'control');
        self::assertTrue($this->schema('compare', 'control')['matches']);
        self::assertSame([], $this->schema('apply', 'control')['applied']);

        // Use the pinned Pickup v1 provider and migration directory in an isolated host.
        $old = require getcwd().'/bootstrap/app.php';
        $old->instance(PickupSchemaSets::class, new PickupSchemaSets($this->studioManifest->migrationsPath(1), 1));
        $old->make(Kernel::class)->bootstrap();
        $this->extraBootedAppInstances[] = $old;
        $this->activateApp($this->app);
        $this->applyStudioSetOnConnection($old, 'pgsql', getenv('DB_DATABASE'), 1);
        $path = $this->workDir.'/previous.json';
        $previous = SchemaComposition::build($this->schemaMap, $this->profile, $this->repoRoot, ['studio/pickup' => 1]);
        file_put_contents($path, json_encode($previous, JSON_THROW_ON_ERROR));
        $this->prior = ['--previous-map' => $path, '--previous-map-sha256' => hash_file('sha256', $path)];
    }

    public function test_clean_and_upgraded_releases_converge_after_module_rollback(): void
    {
        $plan = $this->schema('plan', 'pgsql', $this->prior);
        self::assertSame($plan, $this->schema('plan', 'pgsql', $this->prior));
        foreach (['cms_nodes' => 'flexcms/content', 'cst_pickup_points' => 'studio/pickup',
            'mga_sources' => 'flexcms/media-publication', 'pub_routes' => 'flexcms/publication',
            'ext_requests' => 'flexcms/extensions'] as $table => $owner) {
            self::assertSame($owner.':tenant', $plan['tableOwners'][$table]);
        }
        foreach (['cmz_checkout_offers', 'str_cart_access'] as $table) {
            self::assertSame($this->profile === 'store', isset($plan['tableOwners'][$table]));
        }
        $legacy = new LegacyPointV1Client(app(DatabaseManager::class));
        self::assertFalse(DB::getSchemaBuilder()->hasColumn('cst_pickup_points', 'district'));
        $this->asStaffA(function () use ($legacy): void {
            (new PointRows(app(DatabaseManager::class)))->saveCity($this->siteA, 'city', 'Город');
            $legacy->createPoint($this->siteA, 'old', 'city', 'Пункт', 'Улица, 1');
        });
        $read = fn () => $this->asGuestA(fn () => $legacy->readByCity($this->siteA, 'city'));
        $before = $read();
        self::assertSame('old', $before[0]['id']);
        $history = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        $armed = true;
        app('events')->listen(MigrationStarted::class, static function (MigrationStarted $event) use (&$armed): void {
            if ($armed && $event->name === '2026_12_16_000300_create_pub_tables') {
                self::assertTrue(DB::getSchemaBuilder()->hasTable('cms_nodes'));
                self::assertTrue(DB::table('mod_records')->where('reference', 'cms_nodes')->exists());
                self::assertTrue(DB::table('migrations')->where('migration', '2026_12_16_000100_create_cms_content_tables')->exists());
                $armed = false;
                throw new RuntimeException('between modules');
            }
        });
        try {
            $this->schema('apply', 'pgsql', $this->prior);
            self::fail('Expected a fault after Content and before Publication.');
        } catch (RuntimeException $e) {
            self::assertSame('between modules', $e->getMessage());
        }
        DB::purge('pgsql');
        self::assertFalse(DB::getSchemaBuilder()->hasTable('cms_nodes'));
        self::assertFalse(DB::table('mod_records')->where('reference', 'cms_nodes')->exists());
        self::assertSame($history, DB::table('migrations')->orderBy('id')->pluck('migration')->all());
        self::assertSame($before, $read());

        $applied = $this->schema('apply', 'pgsql', $this->prior);
        self::assertSame($plan['planDigest'], $applied['planDigest']);
        self::assertTrue(DB::getSchemaBuilder()->hasColumn('cst_pickup_points', 'district'));
        self::assertSame($before, $read());
        $upgraded = $this->verifiedHistory('pgsql');
        $this->assertCleanScopeTickets();

        $clean = getenv('T07_DB_V2CLEAN');
        config(['database.connections.clean' => ['database' => $clean] + config('database.connections.pgsql')]);
        $this->guard->resetPublicSchema(DB::connection('clean'), $clean);
        $this->schema('plan', 'clean');
        $this->schema('apply', 'clean');
        self::assertSame($upgraded, $this->verifiedHistory('clean'));
        self::assertTrue($this->schema('compare', 'control')['matches']);
    }

    public function test_package_pins_and_conflicts_are_checked_before_ddl(): void
    {
        $before = $this->schema('plan', 'pgsql', $this->prior);
        $map = $this->schemaMap;
        $pin = $map['profiles'][$this->profile]['connections']['app']['expectedCatalog'];
        unset($map['catalogBaselines'][$pin]['relations']['sit_sites']);
        $this->reject('catalog_baseline_corrupt', fn () => SchemaComposition::build($map, $this->profile, getcwd(), SchemaComposition::CURRENT));
        $this->reject('missing_prerequisite', fn () => SchemaComposition::build($this->schemaMap, $this->profile, getcwd(), ['flexcms/publication' => 1]));
        $map = $this->schemaMap;
        $map['profiles'][$this->profile]['packageTablePrefixes']['other/writer'] = ['cms_'];
        $this->reject('prefix_conflict', fn () => SchemaComposition::build($map, $this->profile, getcwd(), SchemaComposition::CURRENT));

        $tmp = $this->workDir.'/packages/content';
        mkdir($tmp, 0700, true);
        $card = json_decode(file_get_contents(getcwd().'/packages/content/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($card['releases']['v1']['deltaDigest']);
        file_put_contents($tmp.'/schema-map.json', json_encode($card, JSON_THROW_ON_ERROR));
        $this->reject('content_schema_map_corrupt', fn () => SchemaComposition::build(
            $this->schemaMap, $this->profile, $this->workDir, ['flexcms/content' => 1],
        ));

        $content = ContentSchemaManifest::load(getcwd())->delta(1);
        self::assertSame('f268b9e244969cec3badde06426d48754bc14d51697cee496173924ba3d372fb', $content->catalogDigest);
        self::assertSame('1fe270eaaaa87d6a975b095f7acb0a2fae056672f16eadc0d0649d9ead92296d', $this->studioManifest->delta(2)->catalogDigest);
        $copy = $content->normalizedStructure();
        foreach ($copy['moduleRecords'] as &$record) {
            $record['module_name'] = 'other/writer';
        }
        unset($record);
        $this->reject('catalog_baseline_corrupt', fn () => SchemaCatalogSnapshot::pinned($copy, $content->catalogDigest));
        $this->reject('catalog_baseline_corrupt', fn () => SchemaCatalogSnapshot::pinned($copy, null));
        // Both synthetic pins refer to the canonical catalog, independent of claim order.
        $other = SchemaCatalogSnapshot::pinned($copy, '8f14cd2adf072ae8dc12215ccc1879532dcf9c6020fac373025ef13ab1a39b1b');
        $core = SchemaCatalogSnapshot::core($this->schemaMap, $this->profile);
        $core->compose(['flexcms/content' => $content]);
        $core->compose(['other/writer' => $other]);
        $this->reject('duplicate_table', fn () => $core->compose(['flexcms/content' => $content, 'other/writer' => $other]));

        $copy['moduleRecords'][] = $copy['moduleRecords'][0];
        $bad = SchemaCatalogSnapshot::pinned($copy, '7dee4370d072eec7e3ac817059e10e6de54b1ec5966fcffe6dc9e8030497bb43');
        $this->reject('owner_mismatch', fn () => $core->compose(['other/writer' => $bad]));
        self::assertSame($before, $this->schema('plan', 'pgsql', $this->prior));
        self::assertFalse(DB::getSchemaBuilder()->hasTable('cms_nodes'));
        $this->assertCleanScopeTickets();
    }

    private function reject(string $code, callable $action): void
    {
        try {
            $action();
            self::fail("Expected {$code}");
        } catch (SchemaPlanException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    private function verifiedHistory(string $connection): array
    {
        $diff = $this->schema('compare', $connection);
        self::assertTrue($diff['matches']);
        self::assertSame([], $diff['journalDuplicates']);
        $again = $this->schema('apply', $connection);
        self::assertSame([], $again['applied']);
        self::assertSame($diff['snapshot']['journal'], $again['diff']['snapshot']['journal']);
        $names = array_column($diff['snapshot']['journal'], 'migration');
        sort($names, SORT_STRING);

        return [$diff['actualDigest'], $names, $diff['snapshot']['moduleRecords']];
    }

    private function schema(string $mode, string $alias, array $extra = []): array
    {
        $kernel = app(Kernel::class);
        $code = $kernel->call('flexcms:schema', $extra + [
            '--mode' => $mode, '--connection' => $alias, '--profile' => $this->profile,
            '--database' => DB::connection($alias)->getDatabaseName(), '--json' => true,
        ]);
        $output = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $code, json_encode([$output['message'] ?? null,
            $output['context']['diff']['firstDifference'] ?? $output['context']['firstDifference'] ?? $output['firstDifference'] ?? null]));

        return $output;
    }
}
