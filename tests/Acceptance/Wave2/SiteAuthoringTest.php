<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Release\LocalAutoload;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\Publisher\PublisherKeyring;
use ZipArchive;

if (! class_exists(CanonicalJson::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';

/** Read-only gate for the manual browser journey in SiteAuthoring.md. No application fixtures. */
final class SiteAuthoringTest extends TestCase
{
    private const PRODUCT = 'de6dfd21ef0ec7185837b1bf337f69ab2cc76571';

    private const ARCHIVES = [
        'cms' => '6f7e20e7a6aba6a6c1aec10d6e50e99be2a52d21784e9b9e40f0b6eb5e9aab11',
        'store' => '7d89290ffdbd065a75d628617de8b62315e0c76872ff1ddc399aaa74ebec53ea',
    ];

    private function profile(): string
    {
        $profile = (string) getenv('PROFILE');
        self::assertContains($profile, array_keys(self::ARCHIVES));

        return $profile;
    }

    private function json(string $path): array
    {
        self::assertFileIsReadable($path);

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_pinned_pair_signature_tree_and_c3(): void
    {
        $profile = $this->profile();
        $handoff = $this->json('/t43/handoff.json');
        self::assertSame(self::PRODUCT, $handoff['CANDIDATE_SHA']);
        self::assertSame(['product' => self::PRODUCT] + self::ARCHIVES, $handoff['release']);
        self::assertSame([], $handoff['deferred']);
        self::assertSame(self::PRODUCT, trim(file_get_contents('/t43/pair/product.sha')));
        $directory = '/t43/pair/'.$profile;
        self::assertSame(self::ARCHIVES[$profile], hash_file('sha256', $directory.'/application.zip'));
        $verifier = new EnvelopeVerifier(PublisherKeyring::deterministicTestFixture()->trustRoots());
        $release = (new ReleaseVerifier($verifier))->verify(
            $verifier->verify(file_get_contents($directory.'/manifest.json'), VerificationPurpose::Release),
            new ReleaseExpectation($profile === 'store' ? 'flexstore' : 'flexcms', $profile,
                ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')],
                new \DateTimeImmutable, desiredRelease: 'b1'),
        );
        self::assertSame(self::PRODUCT, $release->sourceCommit);
        self::assertSame(self::ARCHIVES[$profile], $release->artifactDigest);
        self::assertSame(hash_file('sha256', $directory.'/plan.json'), $release->packageSetDigest);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($directory.'/application.zip', ZipArchive::CHECKCONS));
        try {
            $tree = $this->json($directory.'/tree.json');
            self::assertCount($zip->numFiles, $tree);
            foreach ($tree as $path => $expected) {
                self::assertFalse(str_starts_with($path, '/') || in_array('..', explode('/', $path), true), $path);
                $stream = $zip->getStream($path);
                self::assertIsResource($stream, $path);
                try {
                    $hash = hash_init('sha256');
                    self::assertSame($expected['bytes'], hash_update_stream($hash, $stream), $path);
                    self::assertSame($expected['sha256'], hash_final($hash), $path);
                } finally {
                    fclose($stream);
                }
            }
            self::assertSame(file_get_contents($directory.'/plan.json'), $zip->getFromName('bootstrap/plan.json'));
            $schema = json_decode($zip->getFromName('profiles/schema-map.json'), true, flags: JSON_THROW_ON_ERROR)['profiles'][$profile];
            $composition = $this->json('/t43/composition.json')[$profile];
            foreach ($composition['deltaDigest'] as $module => $digest) {
                self::assertSame($digest, $module === 'flexstore/storefront'
                    ? $schema['sets']['flexstore/storefront:tenant']['deltaDigest']
                    : $schema['schemaModules'][$module]['deltaDigest'], $module);
            }
            // Follow the UI entry to the existing owners; do not add another writer for the journey.
            foreach (['bootstrap/Admin/SitePanel.php', 'packages/content/src/Http/ContentRoutes.php',
                'packages/content/src/Filament/EditPage.php', 'app/Publication/PublicationPanel.php',
                'app/Publication/views/publication.blade.php', 'themes/agency/theme.json', 'themes/showcase/theme.json'] as $entry) {
                self::assertNotFalse($zip->locateName($entry), $entry);
            }
        } finally {
            $zip->close();
        }
    }

    public function test_authoring_starts_with_empty_databases_or_only_installer_output(): void
    {
        $profile = $this->profile();
        $phase = (string) getenv('T44_PHASE');
        self::assertContains($phase, ['empty', 'installed']);
        $connections = [];
        try {
            foreach (['app', 'control'] as $name) {
                $prefix = $name === 'app' ? 'DB_' : 'DB_CONTROL_';
                $database = (string) getenv($prefix.'DATABASE');
                self::assertSame('test_'.$name, $database);
                $db = new PDO('pgsql:host='.getenv($prefix.'HOST').';dbname='.$database,
                    (string) getenv($prefix.'USERNAME'), (string) getenv($prefix.'PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $connections[$name] = $db;
                $db->exec('BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                self::assertSame(17, (int) $db->query("select current_setting('server_version_num')::int / 10000")->fetchColumn());
                $identities[$name] = $db->query('select system_identifier::text from pg_control_system()')->fetchColumn();
                $tables = $db->query("select tablename from pg_tables where schemaname='public'")->fetchAll(PDO::FETCH_COLUMN);
                if ($phase === 'empty') {
                    self::assertSame([], $tables, $name.' must be empty before the official installer');
                }
            }
            self::assertNotSame($identities['app'], $identities['control']);
            if ($phase === 'empty') {
                self::assertDirectoryDoesNotExist('/site/current');

                return;
            }
            $app = $connections['app'];
            foreach (['sit_users', 'sit_sites', 'aut_role_assignments', 'cms_revisions', 'pub_heads', 'pub_generations'] as $table) {
                self::assertSame(1, (int) $app->query('select count(*) from '.$table)->fetchColumn(), $table);
            }
            $marker = $app->query('select profile, stage, active_release from dlv_installations')->fetchAll(PDO::FETCH_ASSOC);
            self::assertSame([['profile' => $profile, 'stage' => 'ready', 'active_release' => 'b1']], $marker);
            self::assertSame(1, (int) $app->query('select generation from pub_heads')->fetchColumn());
            $commerce = (int) $app->query("select count(*) from pg_tables where schemaname='public' and tablename ~ '^(cmz|str)_'")->fetchColumn();
            $profile === 'cms' ? self::assertSame(0, $commerce) : self::assertGreaterThan(0, $commerce);
            if ($profile === 'store') {
                self::assertSame(0, (int) $app->query('select count(*) from cmz_orders')->fetchColumn());
            }
            self::assertSame(0, (int) $connections['control']->query("select count(*) from corex_scope_tickets where state in ('outstanding','unknown','conflicting')")->fetchColumn());
            $host = $this->json('/site/private/host.json');
            self::assertSame($profile.'.t44.test', $host['domain']);
            self::assertSame($profile, $host['profile']);
        } finally {
            foreach ($connections as $db) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }
    }
}
