<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Release\CompileProfile;
use FlexCMS\Release\ProfileInput;
use FlexCMS\Release\ReadWorkspace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/tools/release/CompileProfile.php';

/**
 * T46 is the read-only acceptance gate for the already produced W2 evidence.
 * The browser and recovery experiments are deliberately consumed by their
 * handoffs. This class only runs the W1 journey again and checks the joins
 * between those immutable inputs.
 */
final class WaveTwoJourneyTest extends TestCase
{
    private const string T43_PRODUCT = 'de6dfd21ef0ec7185837b1bf337f69ab2cc76571';

    private const string T44_SHA = '4101fd8222a124c674d2ca38cddd8f74a31d955c';

    private const string T45_SHA = '56b7fc35e9720234cb19531e8f7121b23ae33ba9';

    private const array ARCHIVES = [
        'cms' => '6f7e20e7a6aba6a6c1aec10d6e50e99be2a52d21784e9b9e40f0b6eb5e9aab11',
        'store' => '7d89290ffdbd065a75d628617de8b62315e0c76872ff1ddc399aaa74ebec53ea',
    ];

    private const array JOURNEY_METHODS = [
        'testJ1CleanProfileAndInstallation',
        'testC1SingleWriter',
        'testJ2EditorAndPublication',
        'testJ3LocalAndSharedEdits',
        'testJ4StudioUpgrade',
        'testJ5ChannelsAndJ6StorePickup',
        'testJ7J8RecoveryAndMissingProof',
    ];

    private function profile(): string
    {
        $profile = (string) getenv('PROFILE');
        self::assertContains($profile, ['cms', 'store', 'studio']);

        return $profile;
    }

    private function root(string $task): string
    {
        $root = (string) (getenv('W2_'.$task.'_ROOT') ?: '/'.strtolower($task));
        self::assertDirectoryIsReadable($root, $task.' artifact root');

        return $root;
    }

    private function json(string $path): array
    {
        self::assertFileIsReadable($path);

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function handoff(string $task): array
    {
        return $this->json($this->root($task).'/handoff.json');
    }

    private function assertPassingProfileTests(array $handoff, string $task, array $profiles): void
    {
        self::assertSame([], $handoff['deferred'] ?? null, $task.' has deferred work');
        self::assertSame(0, $handoff['openTickets'] ?? null, $task.' has open tickets');
        self::assertSame($profiles, $handoff['profiles'] ?? null, $task.' profile order');
        foreach ($profiles as $profile) {
            $entry = $handoff['tests'][$profile] ?? null;
            self::assertIsArray($entry, "$task/$profile tests");
            self::assertIsString($entry['command'] ?? null);
            self::assertNotSame('', trim($entry['command']));
            self::assertSame('pass', $entry['result'] ?? null, "$task/$profile result");
            self::assertIsInt($entry['count'] ?? null, "$task/$profile count");
            self::assertGreaterThan(0, $entry['count'], "$task/$profile count");
            self::assertIsString($entry['log'] ?? null);
            self::assertNotSame('', trim($entry['log']));
            self::assertStringContainsString('--fail-on-empty-test-suite', $entry['command']);
            self::assertStringContainsString('--fail-on-skipped', $entry['command']);
        }
    }

    public function test_whole_journey_and_direct_consumers(): void
    {
        $profile = $this->profile();
        $journey = dirname(__DIR__).'/Journey/WholeJourneyTest.php';
        self::assertFileIsReadable($journey);
        $source = (string) file_get_contents($journey);
        foreach (self::JOURNEY_METHODS as $method) {
            self::assertStringContainsString('function '.$method, $source, $method.' is not in WholeJourneyTest');
        }
        foreach ([
            dirname(__DIR__).'/Journey/PublishedPageJourneyTest.php',
            __DIR__.'/SiteNavigationTest.php',
            __DIR__.'/PanelPublicationTest.php',
            __DIR__.'/SiteSubmissionTest.php',
            __DIR__.'/LocalRestoreTest.php',
        ] as $consumer) {
            self::assertFileIsReadable($consumer);
        }

        // Studio has no application database. CMS executes the W1 gate here.
        // Store runs its J1 checks above, then executes the remaining W1 methods.
        if ($profile === 'studio') {
            return;
        }

        if ($profile === 'store') {
            $this->verifyStoreJ1();
        }

        $log = tempnam(sys_get_temp_dir(), 'w2-journey-');
        self::assertNotFalse($log);
        try {
            $environment = getenv();
            $pitrReport = $this->root('T45').'/'.$profile.'.json';
            self::assertFileIsReadable($pitrReport, $profile.' T45 PITR report');
            $environment['T18_PITR_REPORT'] = $pitrReport;

            $filter = $profile === 'store'
                ? 'testC1SingleWriter|testJ2EditorAndPublication|testJ3LocalAndSharedEdits|testJ4StudioUpgrade|testJ5ChannelsAndJ6StorePickup|testJ7J8RecoveryAndMissingProof'
                : 'WholeJourneyTest';
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit',
                '-c', '/repo/tests/Acceptance/Journey/phpunit.xml',
                '--filter', $filter, '--testdox',
                '--fail-on-empty-test-suite', '--fail-on-skipped',
                '--log-junit', $log,
            ], getcwd(), $environment, timeout: 1800);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            self::assertFileIsReadable($log);
            $junit = (string) file_get_contents($log);
            self::assertStringContainsString('<testsuite', $junit);
            self::assertStringContainsString('tests="', $junit);
        } finally {
            @unlink($log);
        }
    }

    private function verifyStoreJ1(): void
    {
        self::assertDirectoryDoesNotExist('installer');
        $workspace = (new ReadWorkspace)->read('/repo/profiles/workspace.json');
        $expected = (new CompileProfile)->handle(new ProfileInput('store', getcwd(), $workspace));
        $schemaMap = hash_file('sha256', 'profiles/schema-map.json');
        self::assertIsString($schemaMap);
        $expected = new ProfileBootPlan(...[...get_object_vars($expected), 'schemaMap' => $schemaMap]);
        self::assertEquals($expected, ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json'));

        $cold = $this->json('reports/cold.json');
        $warm = $this->json('reports/warm.json');
        self::assertSame([false, true], [$cold['cached'], $warm['cached']]);
        $cold['cached'] = true;
        self::assertSame($cold, $warm);

        $log = tempnam(sys_get_temp_dir(), 'w2-j1-');
        self::assertNotFalse($log);
        $evidence = sys_get_temp_dir().'/w2-j1-'.bin2hex(random_bytes(5));
        self::assertTrue(mkdir($evidence, 0700));
        try {
            $environment = getenv();
            $environment['T17_EVIDENCE'] = $evidence;
            $environment['T18_EVIDENCE_DIR'] = $evidence;
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '-c', '/repo/phpunit.xml',
                '--filter', 'InstallationScopeIsolationTest|testStandaloneFlexSetupInEmptyDir|testInvalidActivationKeyOnStandaloneCli|DemoSeedTest::testProfile|testReceiptRollbackAndLostAck',
                '--log-junit', $log, '--fail-on-empty-test-suite', '--fail-on-skipped', '--fail-on-incomplete',
                '--fail-on-warning', '--fail-on-risky',
            ], getcwd(), $environment, timeout: 600);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            self::assertFileIsReadable($log);
            $cases = simplexml_load_file($log)->xpath('//testcase');
            self::assertNotEmpty($cases);
            $names = array_map(static fn ($case): string => (string) $case['class'].'::'.(string) $case['name'], $cases);
            foreach (['InstallationScopeIsolationTest', 'testStandaloneFlexSetupInEmptyDir', 'testInvalidActivationKeyOnStandaloneCli', 'DemoSeedTest::testProfile', 'testReceiptRollbackAndLostAck'] as $probe) {
                self::assertTrue(array_filter($names, static fn (string $name): bool => str_contains($name, $probe)) !== [], $probe.' probe missing');
            }
        } finally {
            @unlink($log);
            foreach (glob($evidence.'/*') ?: [] as $file) {
                is_file($file) && @unlink($file);
            }
            @rmdir($evidence);
        }
    }

    public function test_t43_t44_t45_inputs_and_release_pair_agree(): void
    {
        $t43 = $this->handoff('T43');
        $t44 = $this->handoff('T44');
        $t45 = $this->handoff('T45');

        self::assertSame(self::T43_PRODUCT, $t43['CANDIDATE_SHA'] ?? null);
        self::assertSame(self::T44_SHA, $t44['CANDIDATE_SHA'] ?? null);
        self::assertSame(self::T45_SHA, $t45['CANDIDATE_SHA'] ?? null);
        self::assertSame(self::T43_PRODUCT, $t44['release']['product'] ?? null);
        self::assertSame(self::T43_PRODUCT, $t45['release']['product'] ?? null);
        self::assertSame(self::T43_PRODUCT, $t45['inputs']['T43'] ?? null);
        self::assertSame($t44['release'] ?? null, $t45['release'] ?? null);
        self::assertSame(['product' => self::T43_PRODUCT] + self::ARCHIVES, $t44['release'] ?? null);
        self::assertSame(['product' => self::T43_PRODUCT] + self::ARCHIVES, $t45['release'] ?? null);

        $this->assertPassingProfileTests($t43, 'T43', ['cms', 'store', 'studio']);
        $this->assertPassingProfileTests($t44, 'T44', ['cms', 'store']);
        $this->assertPassingProfileTests($t45, 'T45', ['cms', 'store']);
        foreach (['cms', 'store'] as $profile) {
            self::assertStringContainsString('SiteAuthoringTest.php', $t44['tests'][$profile]['command']);
            self::assertStringContainsString('T44_PHASE=empty', $t44['tests'][$profile]['command']);
            self::assertStringContainsString('T44_PHASE=installed', $t44['tests'][$profile]['command']);
            self::assertStringContainsString('LocalRestoreTest.php', $t45['tests'][$profile]['command']);
        }
        self::assertSame(['cms', 'store'], $t44['profiles']);
        self::assertSame(['cms', 'store'], $t45['profiles']);
    }

    public function test_signed_archives_and_c3_digest_are_the_same_pair(): void
    {
        $root = $this->root('T43');
        $t43 = $this->handoff('T43');
        $composition = $this->json($root.'/composition.json');
        self::assertFileIsReadable($root.'/pair/product.sha', 'pair/product.sha');
        self::assertSame(self::T43_PRODUCT, trim((string) file_get_contents($root.'/pair/product.sha')));
        foreach (self::ARCHIVES as $profile => $digest) {
            $pair = $root.'/pair/'.$profile;
            foreach (['application.zip', 'manifest.json', 'tree.json', 'plan.json'] as $file) {
                self::assertFileIsReadable($pair.'/'.$file, $profile.'/'.$file);
            }
            self::assertSame($digest, hash_file('sha256', $pair.'/application.zip'), $profile.' archive');
            self::assertArrayHasKey($profile, $composition);
            self::assertNotEmpty($composition[$profile]['deltaDigest'] ?? []);
            foreach ($composition[$profile]['deltaDigest'] as $module => $moduleDigest) {
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) $moduleDigest, $module);
            }
            self::assertSame($digest, $t43['release'][$profile] ?? null);
        }
    }

    public function test_browser_evidence_checks_domain_status_and_isolation(): void
    {
        $root = $this->root('T44');
        self::assertSame(2, $this->handoff('T44')['browserSites'] ?? null);
        self::assertSame(0, $this->handoff('T44')['wrongTargets'] ?? null);

        foreach (['cms', 'store'] as $profile) {
            $browser = $this->json($root.'/'.$profile.'-browser.json');
            self::assertSame($profile, $browser['profile'] ?? null);
            self::assertSame('pass', $browser['result'] ?? null);
            self::assertSame(0, $browser['wrongTargets'] ?? null);
            self::assertSame(0, $browser['humanParticipants'] ?? null);
            self::assertSame('', $browser['profile'] === 'cms' ? ($browser['replayOrderId'] ?? '') : '');
            if ($profile === 'store') {
                self::assertNotSame('', $browser['replayOrderId'] ?? '');
            }
            foreach (['S', 'P', 'N', 'X', 'B'] as $criterion) {
                $check = $browser['checks'][$criterion] ?? null;
                self::assertIsArray($check, $profile.'/'.$criterion);
                $url = (string) ($check['url'] ?? '');
                self::assertSame('https', parse_url($url, PHP_URL_SCHEME));
                self::assertSame($profile.'.t44.test', parse_url($url, PHP_URL_HOST));
                self::assertIsInt($check['status'] ?? null);
                self::assertGreaterThanOrEqual(100, $check['status']);
                self::assertLessThan(600, $check['status']);
                if ($criterion === 'N') {
                    self::assertGreaterThanOrEqual(400, $check['status']);
                } else {
                    self::assertSame(200, $check['status']);
                }
                self::assertArrayNotHasKey('payload', $check);
                self::assertArrayNotHasKey('cookies', $check);
                foreach (($check['screenshots'] ?? []) as $screenshot) {
                    self::assertSame(basename((string) $screenshot), $screenshot);
                    self::assertFileIsReadable($root.'/'.$screenshot);
                }
            }
        }
    }

    public function test_physical_pitr_and_rollback_evidence_has_no_loss(): void
    {
        $handoff = $this->handoff('T45');
        self::assertTrue($handoff['physicalPitr'] ?? false);
        self::assertSame('ok', $handoff['teardown'] ?? null);
        self::assertSame('local', $handoff['scope'] ?? null);
        self::assertStringContainsString('PG17', (string) ($handoff['wiring'] ?? ''));
        self::assertLessThanOrEqual(1800, $handoff['rtoSeconds'] ?? PHP_INT_MAX);
        self::assertLessThanOrEqual(120, $handoff['writePauseSeconds'] ?? PHP_INT_MAX);
        self::assertSame(0, $handoff['lostOrders'] ?? null);
        self::assertSame(0, $handoff['newPosts'] ?? null);

        $root = $this->root('T45');
        foreach (['cms', 'store'] as $profile) {
            $report = $this->json($root.'/'.$profile.'.json');
            self::assertSame($profile, $report['profile'] ?? null);
            foreach (['basebackupOk', 'walArchived', 'walGapBlocked', 'pitrRestored', 'sourceStopped'] as $flag) {
                self::assertTrue($report[$flag] ?? false, $profile.'/'.$flag);
            }
            self::assertNotSame('', (string) ($report['appClusterId'] ?? ''));
            self::assertNotSame('', (string) ($report['controlClusterId'] ?? ''));
            self::assertNotSame($report['appClusterId'], $report['controlClusterId']);
            self::assertSame(0, $report['lostOrders'] ?? null);
            self::assertSame(0, $report['newPosts'] ?? null);
            self::assertSame(0, $report['openTickets'] ?? null);
            self::assertSame([1, 2], $report['timeline'] ?? null);
            self::assertSame(3, $report['restrictionPosition'] ?? null);
            self::assertSame(4, $report['controlRevision'] ?? null);
            self::assertLessThanOrEqual(1800, $report['rtoSeconds'] ?? PHP_INT_MAX);
            self::assertLessThanOrEqual(120, $report['writePauseSeconds'] ?? PHP_INT_MAX);
            if ($profile === 'store') {
                self::assertSame(2, $report['restoredOrderCount'] ?? null);
                self::assertNotSame('', (string) ($report['secondOrderCommitLsn'] ?? ''));
            } else {
                self::assertSame(0, $report['restoredOrderCount'] ?? null);
            }
        }
    }

    public function test_owner_registration_and_instructions_remain_explicit(): void
    {
        foreach ([
            'app/Bridge/Admin/SitePanel.php',
            'packages/content/src/Http/ContentRoutes.php',
            'packages/content/src/Filament/EditPage.php',
            'app/Publication/PublicationPanel.php',
            'app/Publication/views/publication.blade.php',
            'themes/agency/theme.json',
            'themes/showcase/theme.json',
        ] as $entry) {
            self::assertFileIsReadable(dirname(__DIR__, 3).'/'.$entry, $entry);
        }
        $writeSource = (string) file_get_contents(__DIR__.'/PageWorkspaceTest.php');
        self::assertStringContainsString('WorkScopeRunner', $writeSource);
        self::assertStringContainsString('transaction', strtolower($writeSource));
        self::assertStringContainsString('assertStatus', (string) file_get_contents(__DIR__.'/SiteNavigationTest.php'));
        $readme = (string) file_get_contents(__DIR__.'/README.md');
        foreach ([
            'auth/domain/site',
            'flock -x',
            'boot.sh',
            'flex-setup.php install',
            'WaveTwoJourneyTest.php',
            'WholeJourneyTest.php',
            'LocalRestoreTest.php',
            'teardown',
        ] as $needle) {
            self::assertStringContainsString($needle, $readme, $needle.' instruction is missing');
        }
    }
}
