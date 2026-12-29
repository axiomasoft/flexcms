<?php

declare(strict_types=1);

namespace Tests\Acceptance\Journey;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Release\CompileProfile;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Release\ProfileInput;
use FlexCMS\Release\ReadWorkspace;
use PDO;
use PHPUnit\Framework\TestCase;
use Studio\Pickup\Schema\StudioSchemaManifest;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/tools/release/CompileProfile.php';

final class WholeJourneyTest extends TestCase
{
    private string $profile;

    private string $dir;

    protected function setUp(): void
    {
        $this->profile = (string) getenv('PROFILE');
        self::assertContains($this->profile, ['cms', 'store']);
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertNotEmpty(getenv('FLEXCMS_DISPOSABLE_DB_MARKER'));
        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', (string) getenv('CANDIDATE_SHA'));
        static $run;
        $run ??= bin2hex(random_bytes(5));
        $this->dir = (getenv('T18_EVIDENCE_DIR') ?: sys_get_temp_dir())."/$this->profile-$run";
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0700);
        }
    }

    public function test_j1_clean_profile_and_installation(): void
    {
        self::assertDirectoryDoesNotExist('installer');
        $workspace = (new ReadWorkspace)->read('/repo/config/platform/workspace.json');
        $expected = (new CompileProfile)->handle(new ProfileInput($this->profile, getcwd(), $workspace));
        self::assertEquals($expected, ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json'));
        $cold = $this->json('reports/cold.json');
        $warm = $this->json('reports/warm.json');
        self::assertSame([false, true], [$cold['cached'], $warm['cached']]);
        $cold['cached'] = true;
        self::assertSame($cold, $warm);
        $this->probes('J1', [
            'InstallationScopeIsolationTest', 'testStandaloneFlexSetupInEmptyDir', 'testInvalidActivationKeyOnStandaloneCli',
            'DemoSeedTest::testProfile', ...($this->profile === 'store' ? ['testReceiptRollbackAndLostAck'] : []),
        ]);
    }

    public function test_c1_single_writer(): void
    {
        $writers = ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json')->writers;
        $this->expectExceptionMessage('two writers media');
        CompileProfile::claim($writers, 'media', 'studio/other');
    }

    public function test_j2_editor_and_publication(): void
    {
        $this->probes('J2', [
            'testJ2PublishDelivery', 'testNegativeHttpSecurityOrder', 'testBRollbackWithCurrentPermissions',
            'testUploadAdmissionBeforePayload', 'testSharedBytesAndRevokeOne',
            'testRevokeAfterPreviewDeniesLivewirePhpApiAndQueue',
        ]);
        $this->probes('J2-editor', ['testRev2AdminHtmlShell', 'testRollbackDiscardDraftRestoreRevision'],
            ['SITES_DEPLOYMENT' => 't09']);
    }

    public function test_j3_local_and_shared_edits(): void
    {
        $this->probes('J3-v1', ['PublishedPageJourneyTest'], file: __DIR__.'/PublishedPageJourneyTest.php');
        $this->probes('J3', [
            'testJ3SharedSectionImpact', 'testTwoWritersCompeting', 'testBrokenOutboxRollsBackHeadSwitch',
        ]);
        $this->probes('J3-editor', ['testRev2SectionValuesUi', 'testRev2ConfirmScopeDetects'],
            ['SITES_DEPLOYMENT' => 't09']);
    }

    public function test_j4_studio_upgrade(): void
    {
        $this->probes('J4', [
            'testAllFifteenC5VariantAndAssetCases' => 15, 'testCheckOverrideCompatibility', 'testRollbackRestoresPreviousRelease',
            'testEquivalentPlan',
            ...($this->profile === 'cms'
                ? ['testFullScale100kBackfill', 'testRollbackWindowOldCode']
                : ['testStudioPickupV1ToV2CompatibleUpgrade', 'testGitAndFilamentProposal']),
        ], ['SITES_DEPLOYMENT' => 't07']);
    }

    public function test_j5_channels_and_j6_store_pickup(): void
    {
        $this->probes('J5', ['testStaffAccessPrecedesWireValidation', 'PreviousClientTest' => 4,
            ...($this->profile === 'store' ? ['testCurrentOffer'] : [])]);
        if ($this->profile === 'store') {
            if ($sql = getenv('T16_G43_SQL')) {
                self::assertSame('6d21d83acb82f2346353ccb75ef23263131557a9495826742bce9acadc4625e5', hash_file('sha256', $sql));
            }
            $this->probes('J6-P6', ['CheckoutBoundaryTest' => 6], ['DB_DATABASE' => getenv('P6_DISPOSABLE_DB')]);
            $this->probes('J6', ['DemoSeedTest::testApi', 'DemoSeedTest::testBrowser',
                'DemoSeedTest::testSplitConnection', 'CheckoutRetryTest' => 6], ['T16_EVIDENCE_DIR' => $this->dir]);
        }
    }

    public function test_j7_j8_recovery_and_missing_proof(): void
    {
        $profile = $this->profile;
        $this->probes('J7', ['ExtensionLeaseTest' => 6]);
        $this->probes('J7-v1', ['testJ7HtmlApiV1AndNMinusOne']);
        $this->probes('J8-A', ['testStandAReleaseLifecycle', 'testNegativeControlsAndFailureGates']);
        // Keep B last. Each setup resets the independent receiver.
        $this->probes('J8-B', ['testStandBIsolatedRecovery']);
        $lease = $this->json("$this->dir/J7-$profile.json");
        $pages = $this->json("$this->dir/J7-c6-parity-$profile.json");
        $a = $this->json("$this->dir/stand-a-$profile.json");
        $b = $this->json("$this->dir/stand-b-$profile.json");
        foreach ([$lease, $pages, $a, $b] as $record) {
            self::assertSame($profile, $record['profile']);
        }
        self::assertSame(getenv('CANDIDATE_SHA'), $lease['candidate']);
        self::assertSame(hash_file('sha256', 'composer.lock'), $lease['before']['lock']);
        $archive = glob("/t03/artifacts/$profile/*/application.zip");
        self::assertCount(1, $archive);
        self::assertSame($this->json('/t03/handoff.json')['profiles'][$profile]['releaseArtifacts']['checksums']['application.zip'],
            $lease['before']['archive']);
        self::assertSame($lease['binding']['digest'], $pages['packageDigest']);
        foreach ([44, 45, 46] as $generation) {
            self::assertSame($lease['htmlSha256'][$generation], $pages["g$generation"]['htmlSha256']);
        }
        // d8 is a different draft in the T17 lease fixture. Compare within the T18 branch.
        self::assertSame($pages['d8Hash'], $a['d8Hash']);
        self::assertSame($a['journal'][3], $b['seal']['releaseId']);
        self::assertSame([56, 58, 4], [$b['seal']['restrictionPositionAtRestore'], $b['restrictionPosition'], $b['controlRevision']]);
        self::assertNotSame($b['restoreEpochFrom'], $b['restoreEpochTo']);

        $proof = ['candidate' => $lease['candidate'], 'profile' => $profile, 'lock' => $lease['before']['lock'],
            'recovery' => $b, 'projection' => $pages['g46']];
        $local = [];
        if ($profile === 'store') {
            $proof['GET'] = $this->pg('T16_RECEIVER_PG')->query(<<<'SQL'
                SELECT i.order_id, i.event_id FROM rcpt_inbox i
                JOIN rcpt_requests r ON r.path = '/test/v1/events/' || i.source || '/' || i.event_id
                WHERE r.method = 'GET' AND r.status = 200 ORDER BY i.order_id
                SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
            $local = $this->pg('DB')->query(<<<'SQL'
                SELECT o.id, m.event_id FROM cmz_orders o
                JOIN cmz_outbox_messages m ON m.aggregate_ref = 'order:' || o.id
                WHERE m.delivered_at IS NOT NULL ORDER BY o.id
                SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
            self::assertCount(2, array_unique($local));
            self::assertSame($local, $proof['GET']);
            self::assertSame([2, 2, 0, 0], array_values($b['outcomes']));
        }

        $this->checkCopies($proof, $pages, $local);
        $proof['catalogMismatches'] = $this->catalogMismatches();
        self::assertSame([], $proof['catalogMismatches'], 'C3 catalog digests must match cleanly on both cms and store');
        $proof['status'] = 'awaiting_review';
        printf("%s C3 %s\n", $profile, $proof['status']);
        file_put_contents("$this->dir/proof.json", json_encode($proof, JSON_THROW_ON_ERROR));
    }

    /** Check owner pins independently of the publication fixture, which migrates the combined stack. */
    private function catalogMismatches(): array
    {
        if (! class_exists(ContentSchemaManifest::class)) {
            require_once '/repo/tools/release/LocalAutoload.php';
            LocalAutoload::register('/repo');
        }
        $map = $this->json('config/platform/schema-map.json');
        $pickup = StudioSchemaManifest::load('/repo');
        $issues = [];
        foreach ([['Content', ContentSchemaManifest::load('/repo'), 1], ['Pickup', $pickup, 1], ['Pickup', $pickup, 2]] as [$name, $manifest, $version]) {
            try {
                $manifest->buildExpectedCatalog($map, $this->profile, $version, 'pgsql', getenv('DB_DATABASE'));
            } catch (SchemaPlanException $e) {
                if ($e->errorCode !== 'catalog_baseline_corrupt') {
                    throw $e;
                }
                $issues["$name.v$version"] = $e->context;
            }
        }

        return $issues;
    }

    private function checkCopies(array &$proof, array $pages, array $local): void
    {
        $profile = $this->profile;
        // Pin the studio addition independently of the two product roots.
        $lock = $this->json('/repo/editions/agency/composer.lock');
        self::assertSame(hash_file('sha256', '/repo/editions/agency/composer.lock'), hash_file('sha256', '/studio/composer.lock'));
        $yaml = array_column($lock['packages'], null, 'name')['symfony/yaml'];
        $root = '/studio/vendor/symfony/yaml/';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($root))] = $file->getPathname();
            }
        }
        ksort($files, SORT_STRING);
        $fingerprint = static function (array $files, bool $change = false): string {
            $manifest = '';
            foreach ($files as $name => $path) {
                $bytes = file_get_contents($path);
                if ($change && $name === 'Yaml.php') {
                    $bytes .= ' ';
                }
                $manifest .= hash('sha256', $bytes)."  $name\n";
            }

            return hash('sha256', $manifest);
        };
        $proof['studio'] = [$yaml['version'], $fingerprint($files)];
        $gap = static function (array $copy) use ($profile, $pages, $local): ?string {
            if (($copy['studio'] ?? null) !== ['v8.2.1', 'ad81ba6d15aedad6defa8e99f4649076ce37efebc9b74f913b59dc684c48b96a']) {
                return 'C1/J4/J8 studio';
            }
            if (($copy['profile'] ?? null) !== $profile || ($copy['candidate'] ?? null) !== getenv('CANDIDATE_SHA')) {
                return 'C1/J1 identity';
            }
            if (($copy['projection']['apiGeneration'] ?? null) !== 'g46'
                || ($copy['projection']['nMinusOneRequired'] ?? null) !== $pages['g44']['nMinusOneRequired']) {
                return 'C6/J7 N-1';
            }
            $restore = $copy['recovery'] ?? [];
            if (($restore['profile'] ?? null) !== $profile || ($restore['restrictionPosition'] ?? null) !== 58
                || ($restore['seal']['decision'] ?? null) !== 'CONTINUE_RECONCILIATION'
                || ($restore['seal']['releaseId'] ?? null) !== 'b2-studio-1') {
                return 'C10/J8 recovery';
            }
            if ($profile === 'store' && ($copy['GET'] ?? []) !== $local) {
                return 'C7/J8 GET';
            }

            return null;
        };
        self::assertNull($gap($proof));
        $copy = $proof;
        $copy['profile'] = $profile === 'cms' ? 'store' : 'cms';
        self::assertSame('C1/J1 identity', $gap($copy));
        $copy = $proof;
        $copy['studio'][1] = $fingerprint($files, true);
        self::assertSame('C1/J4/J8 studio', $gap($copy));
        $copy = $proof;
        $copy['projection'] = $pages['g44'];
        self::assertSame('C6/J7 N-1', $gap($copy));
        $copy = $proof;
        unset($copy['projection']['nMinusOneRequired']);
        self::assertSame('C6/J7 N-1', $gap($copy));
        $copy = $proof;
        unset($copy['recovery']);
        self::assertSame('C10/J8 recovery', $gap($copy));
        if ($profile === 'store') {
            $copy = $proof;
            array_pop($copy['GET']);
            self::assertSame('C7/J8 GET', $gap($copy));
        }
        self::assertNull($gap($proof));
    }

    /** Each selection uses the owner's PHPUnit configuration and its own process and Laravel state. */
    private function probes(string $step, array $selection, array $env = [], ?string $file = null): void
    {
        $filters = [];
        foreach ($selection as $key => $value) {
            $filters[is_int($key) ? $value : $key] = is_int($key) ? 1 : $value;
        }
        $xml = "$this->dir/$step.xml";
        $config = $step === 'J6-P6' ? '/repo/tests/Acceptance/P6/phpunit.xml' : '/repo/phpunit.xml';
        $run = new Process([
            PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '-c', $config,
            '--filter', implode('|', array_keys($filters)), '--log-junit', $xml,
            '--fail-on-skipped', '--fail-on-incomplete', '--fail-on-warning', '--fail-on-risky', '--fail-on-empty-test-suite',
            ...($file ? [$file] : []),
        ], getcwd(), $env + ['T17_EVIDENCE' => $this->dir, 'T18_EVIDENCE_DIR' => $this->dir]);
        $run->setTimeout(600);
        $run->run();
        if (! $run->isSuccessful()) {
            // Keep response bodies and database connection details out of the handoff.
            $failed = [];
            if (is_file($xml) && filesize($xml)) {
                foreach (simplexml_load_file($xml)->xpath('//testcase[error or failure or skipped]') as $case) {
                    $failed[] = (string) $case['name'];
                }
                unlink($xml);
            }
            self::fail("$step failed (exit {$run->getExitCode()}) ".implode(', ', $failed));
        }
        $cases = simplexml_load_file($xml)->xpath('//testcase');
        self::assertCount(array_sum($filters), $cases, $step);
        $names = [];
        $assertions = 0;
        foreach ($cases as $case) {
            $names[] = $case['class'].'::'.$case['name'];
            $assertions += (int) $case['assertions'];
        }
        foreach ($filters as $filter => $count) {
            self::assertCount($count, array_filter($names, fn ($name) => str_contains($name, $filter)), "$step $filter");
        }
        self::assertGreaterThan(0, $assertions);
        $pending = $this->pg('DB_CONTROL')->query("SELECT count(*) FROM corex_scope_tickets
            WHERE state IN ('outstanding','unknown','conflicting')")->fetchColumn();
        self::assertSame(0, $pending);
        printf("%s %s tests=%d assertions=%d openTickets=%d %s\n", $this->profile, $step, count($cases), $assertions, $pending, $xml);
    }

    private function pg(string $prefix): PDO
    {
        $host = getenv($prefix.'_HOST');
        $db = getenv($prefix.($prefix === 'T16_RECEIVER_PG' ? '_DB' : '_DATABASE'));

        return new PDO("pgsql:host=$host;dbname=$db", getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
    }

    private function json(string $path): array
    {
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
