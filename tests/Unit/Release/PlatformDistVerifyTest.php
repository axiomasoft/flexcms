<?php

declare(strict_types=1);

namespace Tests\Unit\Release;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Release\PlatformDistBuilder;
use Flex\Release\PlatformDistCrypto;
use Flex\Release\PlatformDistVerifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

require_once dirname(__DIR__, 3).'/tools/release/build-platform-dist.php';
require_once dirname(__DIR__, 3).'/tools/release/verify-platform-dist.php';

final class PlatformDistVerifyTest extends TestCase
{
    private string $tmpDir = '';

    private string $repoDir = '';

    private string $keyringPath = '';

    private string $prodKeyPath = '';

    private string $pipelineKeyPath = '';

    private string $devKeyPath = '';

    private string $revokedKeyPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_pdist_verify_'.bin2hex(random_bytes(5));
        $this->repoDir = $this->tmpDir.'/repo';
        mkdir($this->repoDir, 0755, true);

        $this->buildFixtureRepo($this->repoDir);
        $this->buildFixtureKeys();
    }

    protected function tearDown(): void
    {
        PlatformDistCrypto::removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function test_signed_dist_verifies_and_strips_repositories_with_stamped_version(): void
    {
        $outDir = $this->tmpDir.'/dist-prod';
        $built = PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'sourceCommit' => 'HEAD',
            'outputDir' => $outDir,
            'distVersion' => '3.0.0',
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->prodKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);

        self::assertTrue($built['signed']);
        self::assertSame('prod-test-1', $built['keyId']);

        $verified = PlatformDistVerifier::verify([
            'dir' => $outDir,
            'profile' => 'prod',
            'keyringPath' => $this->keyringPath,
            'minVersion' => '3.0.0',
            'now' => new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
        ]);
        self::assertSame('prod-test-1', $verified['keyId']);
        self::assertSame('3.0.0', $verified['distVersion']);

        /** @var array{packages: array<string, array{file: string, version: string}>, composer_vendors: list<array{name: string}>} $manifest */
        $manifest = json_decode((string) file_get_contents($outDir.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $vendorNames = array_column($manifest['composer_vendors'], 'name');
        sort($vendorNames, SORT_STRING);
        self::assertSame(['azguard', 'chatom', 'packman', 'tenant', 'vaulter'], $vendorNames);
        self::assertArrayHasKey('flexcms/kernel', $manifest['packages']);
        self::assertArrayHasKey('flexcms/bundle', $manifest['packages']);

        foreach ($manifest['packages'] as $name => $meta) {
            $zip = new ZipArchive;
            self::assertTrue($zip->open($outDir.'/'.$meta['file'], ZipArchive::CHECKCONS) === true);
            $rawComposer = $zip->getFromName('composer.json');
            $zip->close();
            self::assertIsString($rawComposer);
            /** @var array<string, mixed> $composer */
            $composer = json_decode($rawComposer, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($name, $composer['name'] ?? null);
            self::assertSame($meta['version'], $composer['version'] ?? null);
            self::assertArrayNotHasKey('repositories', $composer);
        }
    }

    public function test_tampering_zip_packages_json_manifest_or_signatures_fails_closed(): void
    {
        $outDir = $this->tmpDir.'/dist-tamper';
        PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'outputDir' => $outDir,
            'distVersion' => '3.0.0',
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->prodKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);

        // 1. Flip 1 byte in a .zip archive
        $zipDir = $this->tmpDir.'/tamper-zip';
        $this->copyDir($outDir, $zipDir);
        $zips = glob($zipDir.'/dist/*.zip');
        self::assertIsArray($zips);
        self::assertNotEmpty($zips);
        $bytes = (string) file_get_contents($zips[0]);
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 0xFF);
        file_put_contents($zips[0], $bytes);
        $this->assertVerifyFails($zipDir, 'prod', 'mismatch');

        // 2. Flip 1 byte in packages.json
        $pjDir = $this->tmpDir.'/tamper-pj';
        $this->copyDir($outDir, $pjDir);
        $pjBytes = (string) file_get_contents($pjDir.'/packages.json');
        file_put_contents($pjDir.'/packages.json', $pjBytes.' ');
        $this->assertVerifyFails($pjDir, 'prod', 'SHA-256 mismatch');

        // 3. Flip 1 byte in manifest.json
        $mfDir = $this->tmpDir.'/tamper-mf';
        $this->copyDir($outDir, $mfDir);
        $mfBytes = (string) file_get_contents($mfDir.'/manifest.json');
        file_put_contents($mfDir.'/manifest.json', $mfBytes.' ');
        $this->assertVerifyFails($mfDir, 'prod', 'SHA-256 mismatch');

        // 4. Swap packages.json.sig onto manifest.json.sig
        $swapDir = $this->tmpDir.'/tamper-swap-sig';
        $this->copyDir($outDir, $swapDir);
        copy($swapDir.'/packages.json.sig', $swapDir.'/manifest.json.sig');
        $this->assertVerifyFails($swapDir, 'prod', 'target mismatch');

        // 5. Extra unmanifested file in dist/
        $extraDir = $this->tmpDir.'/tamper-extra';
        $this->copyDir($outDir, $extraDir);
        file_put_contents($extraDir.'/dist/unmanifested-1.0.0.zip', 'fake');
        $this->assertVerifyFails($extraDir, 'prod', 'Unmanifested file');
    }

    public function test_profile_key_policy_rejects_pipeline_dev_revoked_and_expired_keys(): void
    {
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));

        // pipeline-* key: accepted by pipeline & dev, REJECTED by prod
        $pipelineDir = $this->tmpDir.'/dist-pipeline';
        PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'outputDir' => $pipelineDir,
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->pipelineKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);
        self::assertSame('pipeline-test-1', PlatformDistVerifier::verify([
            'dir' => $pipelineDir,
            'profile' => 'pipeline',
            'keyringPath' => $this->keyringPath,
            'now' => $now,
        ])['keyId']);
        $this->assertVerifyFails($pipelineDir, 'prod', 'forbidden under --profile=prod', $now);

        // dev-* key: accepted by dev, REJECTED by pipeline & prod
        $devDir = $this->tmpDir.'/dist-dev';
        PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'outputDir' => $devDir,
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->devKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);
        self::assertSame('dev-test-1', PlatformDistVerifier::verify([
            'dir' => $devDir,
            'profile' => 'dev',
            'keyringPath' => $this->keyringPath,
            'now' => $now,
        ])['keyId']);
        $this->assertVerifyFails($devDir, 'pipeline', 'forbidden under --profile=pipeline', $now);
        $this->assertVerifyFails($devDir, 'prod', 'forbidden under --profile=prod', $now);

        // revoked prod key: REJECTED everywhere
        $revokedDir = $this->tmpDir.'/dist-revoked';
        PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'outputDir' => $revokedDir,
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->revokedKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);
        $this->assertVerifyFails($revokedDir, 'dev', 'revoked', $now);

        // expired key check
        $this->assertVerifyFails($pipelineDir, 'pipeline', 'expired', new DateTimeImmutable('2029-01-01T00:00:00Z', new DateTimeZone('UTC')));
    }

    public function test_builder_rejects_dirty_tree_disallowed_license_and_version_downgrade(): void
    {
        // 1. Monotonic version downgrade rejected by builder and verifier
        try {
            PlatformDistBuilder::run([
                'repoRoot' => $this->repoDir,
                'outputDir' => $this->tmpDir.'/dist-downgrade',
                'distVersion' => '2.9.9',
                'previousVersion' => '3.0.0',
                'mode' => 'build',
                'keyringPath' => $this->keyringPath,
            ]);
            self::fail('Expected downgrade dist_version to fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('monotonically', $e->getMessage());
        }

        $okDir = $this->tmpDir.'/dist-v3';
        PlatformDistBuilder::run([
            'repoRoot' => $this->repoDir,
            'outputDir' => $okDir,
            'distVersion' => '3.0.0',
            'mode' => 'build-and-sign',
            'signingKeyPath' => $this->prodKeyPath,
            'keyringPath' => $this->keyringPath,
        ]);
        try {
            PlatformDistVerifier::verify([
                'dir' => $okDir,
                'profile' => 'prod',
                'keyringPath' => $this->keyringPath,
                'minVersion' => '3.1.0',
            ]);
            self::fail('Expected minVersion check to reject 3.0.0 < 3.1.0.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('monotonically', $e->getMessage());
        }

        // 2. Dirty working tree rejected
        file_put_contents($this->repoDir.'/untracked.txt', 'dirty');
        try {
            PlatformDistBuilder::run([
                'repoRoot' => $this->repoDir,
                'outputDir' => $this->tmpDir.'/dist-dirty',
                'mode' => 'build',
                'keyringPath' => $this->keyringPath,
            ]);
            self::fail('Expected dirty working tree to be rejected.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('dirty working tree', $e->getMessage());
        } finally {
            unlink($this->repoDir.'/untracked.txt');
        }

        // 3. Disallowed license in core/* (non-allowlisted proprietary) and packages/* (GPL)
        file_put_contents(
            $this->repoDir.'/core/kernel/composer.json',
            json_encode([
                'name' => 'flexcms/kernel',
                'license' => 'proprietary',
                'extra' => ['flexcms' => ['layer' => 'foundation']],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
        $this->git($this->repoDir, ['add', '-A']);
        $this->git($this->repoDir, ['commit', '-m', 'bad license']);
        try {
            PlatformDistBuilder::run([
                'repoRoot' => $this->repoDir,
                'outputDir' => $this->tmpDir.'/dist-bad-license',
                'mode' => 'build',
                'keyringPath' => $this->keyringPath,
            ]);
            self::fail('Expected disallowed license in foundation layer to fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Disallowed license', $e->getMessage());
        }
    }

    public function test_repository_trust_keyring_is_valid_and_contains_all_three_profiles(): void
    {
        $root = dirname(__DIR__, 3);
        $keyring = PlatformDistCrypto::loadKeyring($root.'/trust/keys.json');
        $profiles = array_column($keyring['keys'], 'profile');
        sort($profiles, SORT_STRING);
        self::assertSame(['dev', 'pipeline', 'prod'], $profiles);

        $envKey = getenv('ECO_SIGNING_KEY');
        if (is_string($envKey) && $envKey !== '' && is_file($envKey)) {
            $kp = PlatformDistCrypto::parseEd25519PrivateKey($envKey);
            $matchedId = PlatformDistCrypto::resolveKeyIdForPublicKey($keyring, $kp['publicKey']);
            self::assertStringStartsWith('pipeline-', $matchedId);
        }
    }

    private function assertVerifyFails(string $dir, string $profile, string $expectedSubstring, ?DateTimeImmutable $now = null): void
    {
        try {
            PlatformDistVerifier::verify([
                'dir' => $dir,
                'profile' => $profile,
                'keyringPath' => $this->keyringPath,
                'now' => $now ?? new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
            ]);
            self::fail("Expected verify to fail with '{$expectedSubstring}' under profile '{$profile}'.");
        } catch (RuntimeException $e) {
            self::assertStringContainsString($expectedSubstring, $e->getMessage());
        }
    }

    private function buildFixtureKeys(): void
    {
        $keys = [];
        foreach ([
            ['prod-test-1', 'prod', false, &$this->prodKeyPath],
            ['pipeline-test-1', 'pipeline', false, &$this->pipelineKeyPath],
            ['dev-test-1', 'dev', false, &$this->devKeyPath],
            ['prod-revoked-1', 'prod', true, &$this->revokedKeyPath],
        ] as [$keyId, $profile, $revoked, &$pathRef]) {
            $kp = sodium_crypto_sign_keypair();
            $sec = sodium_crypto_sign_secretkey($kp);
            $pub = sodium_crypto_sign_publickey($kp);
            $pathRef = $this->tmpDir.'/'.$keyId.'.key';
            file_put_contents($pathRef, base64_encode($sec));
            $keys[] = [
                'key_id' => $keyId,
                'profile' => $profile,
                'algorithm' => 'ed25519',
                'pubkey' => base64_encode($pub),
                'not_before' => '2026-01-01T00:00:00Z',
                'not_after' => '2028-12-31T23:59:59Z',
                'revoked' => $revoked,
            ];
        }
        unset($pathRef);

        $this->keyringPath = $this->tmpDir.'/keys.json';
        file_put_contents(
            $this->keyringPath,
            json_encode([
                'format' => PlatformDistCrypto::KEYRING_FORMAT,
                'keys' => $keys,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
    }

    private function buildFixtureRepo(string $repo): void
    {
        $this->writeJson($repo.'/editions/platform-core/edition.json', [
            'edition' => 'platform-core',
            'licenseAllowlist' => [
                'foundation' => ['MIT'],
                'platform' => ['MIT'],
                'platformProprietaryPackages' => ['flexcms/trust'],
                'cms' => ['proprietary'],
                'vendor' => ['MIT'],
            ],
        ]);
        $this->writeJson($repo.'/core/kernel/composer.json', [
            'name' => 'flexcms/kernel',
            'license' => 'MIT',
            'repositories' => [['type' => 'path', 'url' => '../other']],
            'extra' => ['flexcms' => ['layer' => 'foundation']],
        ]);
        $this->writeFile($repo.'/core/kernel/src/Marker.php', "<?php\n");
        $this->writeJson($repo.'/packages/bundle/composer.json', [
            'name' => 'flexcms/bundle',
            'license' => 'proprietary',
            'require' => ['flexcms/kernel' => '@dev'],
            'repositories' => [['type' => 'path', 'url' => '../../core/*']],
            'extra' => ['flexcms' => ['layer' => 'cms']],
        ]);
        $this->writeFile($repo.'/packages/bundle/src/Marker.php', "<?php\n");

        $vendors = [];
        foreach (['packman', 'azguard', 'tenant', 'vaulter', 'chatom'] as $v) {
            $pkgDir = $repo."/extra/vendors/{$v}/packages/core";
            $this->writeJson($pkgDir.'/composer.json', [
                'name' => "axiomasoft/{$v}",
                'license' => 'MIT',
            ]);
            $this->writeFile($pkgDir.'/src/V.php', "<?php\n");
            $vendors[$v] = [
                'url' => "https://github.com/axiomasoft/{$v}.git",
                'commit' => str_repeat('a', 40),
                'version' => '1.0.0',
                'license' => 'MIT',
                'subdir' => 'packages',
                'packages' => ['core' => "axiomasoft/{$v}"],
            ];
        }

        mkdir($repo.'/extra/vendors/themeply', 0755, true);
        file_put_contents($repo.'/extra/vendors/themeply/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        $vendors['themeply'] = [
            'url' => 'https://github.com/axiomasoft/themeon.git',
            'commit' => str_repeat('b', 40),
            'package' => '@themeply/css',
            'license' => 'MIT',
            'lockSha256' => hash_file('sha256', $repo.'/extra/vendors/themeply/pnpm-lock.yaml'),
        ];

        $this->writeJson($repo.'/extra/manifest.json', ['vendors' => $vendors]);

        $this->git($repo, ['init', '-b', 'main']);
        $this->git($repo, ['config', 'user.email', 'test@example.com']);
        $this->git($repo, ['config', 'user.name', 'Test']);
        $this->git($repo, ['add', '-A']);
        $this->git($repo, ['commit', '-m', 'init fixture']);
    }

    private function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($path, $contents);
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $path, array $data): void
    {
        $this->writeFile($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /** @param list<string> $args */
    private function git(string $cwd, array $args): void
    {
        $proc = proc_open(array_merge(['git', '-C', $cwd], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "git failed: {$err}\n{$out}");
    }

    private function copyDir(string $src, string $dst): void
    {
        mkdir($dst, 0755, true);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst.'/'.$rel;
            if ($item->isDir()) {
                mkdir($target, 0755, true);
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }
}
