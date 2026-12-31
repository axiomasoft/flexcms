<?php

declare(strict_types=1);

namespace Tests\Unit\Release;

use FlexCMS\Release\PlatformDistBuilder;
use FlexCMS\Release\PlatformDistCrypto;
use FlexCMS\Release\PlatformDistVerifier;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/tools/release/build-platform-dist.php';
require_once dirname(__DIR__, 3).'/tools/release/verify-platform-dist.php';

final class PlatformDistDeterminismTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_pdist_det_'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        PlatformDistCrypto::removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function test_two_unsigned_builds_are_byte_identical_and_separate_sign_verifies(): void
    {
        $repo = $this->tmpDir.'/repo';
        $this->buildFixtureRepo($repo);

        $dirA = $this->tmpDir.'/run-a';
        $dirB = $this->tmpDir.'/run-b';

        $resA = PlatformDistBuilder::run([
            'repoRoot' => $repo,
            'sourceCommit' => 'HEAD',
            'outputDir' => $dirA,
            'distVersion' => '3.0.0',
            'mode' => 'build',
        ]);
        $resB = PlatformDistBuilder::run([
            'repoRoot' => $repo,
            'sourceCommit' => 'HEAD',
            'outputDir' => $dirB,
            'distVersion' => '3.0.0',
            'mode' => 'build',
        ]);

        self::assertFalse($resA['signed']);
        self::assertFalse($resB['signed']);
        self::assertSame($resA['manifestSha256'], $resB['manifestSha256']);
        self::assertSame($resA['packagesJsonSha256'], $resB['packagesJsonSha256']);

        $treeA = $this->collectDigests($dirA);
        $treeB = $this->collectDigests($dirB);
        self::assertSame($treeA, $treeB);
        self::assertArrayNotHasKey('manifest.json.sig', $treeA);
        self::assertArrayNotHasKey('packages.json.sig', $treeA);

        // Separate sign stage on dirA leaves payload byte-identical and passes verification.
        $kp = sodium_crypto_sign_keypair();
        $keyPath = $this->tmpDir.'/pipeline.key';
        $keyringPath = $this->tmpDir.'/keys.json';
        file_put_contents($keyPath, base64_encode(sodium_crypto_sign_secretkey($kp)));
        file_put_contents($keyringPath, json_encode([
            'format' => PlatformDistCrypto::KEYRING_FORMAT,
            'keys' => [[
                'key_id' => 'pipeline-det-1',
                'profile' => 'pipeline',
                'algorithm' => 'ed25519',
                'pubkey' => base64_encode(sodium_crypto_sign_publickey($kp)),
                'not_before' => '2026-01-01T00:00:00Z',
                'not_after' => '2028-12-31T23:59:59Z',
                'revoked' => false,
            ]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $signed = PlatformDistBuilder::run([
            'repoRoot' => $repo,
            'outputDir' => $dirA,
            'mode' => 'sign',
            'signingKeyPath' => $keyPath,
            'keyringPath' => $keyringPath,
        ]);
        self::assertTrue($signed['signed']);
        self::assertSame($resA['manifestSha256'], $signed['manifestSha256']);
        self::assertSame($resA['packagesJsonSha256'], $signed['packagesJsonSha256']);

        $verified = PlatformDistVerifier::verify([
            'dir' => $dirA,
            'profile' => 'pipeline',
            'keyringPath' => $keyringPath,
        ]);
        self::assertSame('pipeline-det-1', $verified['keyId']);
    }

    public function test_platform_core_edition_declares_twelve_mandatory_mit_core_packages(): void
    {
        $root = dirname(__DIR__, 3);
        /** @var array{edition: string, commerce: bool, b2b: bool, tenancy: bool, chat: bool, packages: list<string>} $edition */
        $edition = json_decode((string) file_get_contents($root.'/editions/platform-core/edition.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('platform-core', $edition['edition']);
        self::assertFalse($edition['commerce']);
        self::assertFalse($edition['b2b']);
        self::assertFalse($edition['tenancy']);
        self::assertFalse($edition['chat']);
        self::assertCount(12, $edition['packages']);

        $expected = [
            'flexcms/sdk',
            'flexcms/kernel',
            'flexcms/foundation',
            'flexcms/schema',
            'flexcms/wire',
            'flexcms/outbox',
            'flexcms/runtime',
            'flexcms/access',
            'flexcms/operations',
            'flexcms/panels',
            'flexcms/admin-kit',
            'flexcms/dam',
        ];
        self::assertSame($expected, $edition['packages']);

        foreach ($edition['packages'] as $pkgName) {
            $dirName = substr($pkgName, strlen('flexcms/'));
            $composerPath = $root.'/core/'.$dirName.'/composer.json';
            self::assertFileExists($composerPath);
            /** @var array{license: string} $composer */
            $composer = json_decode((string) file_get_contents($composerPath), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('MIT', $composer['license'], "{$pkgName} in platform-core must be MIT.");
        }
    }

    /** @return array<string, string> */
    private function collectDigests(string $dir): array
    {
        $digests = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo || ! $item->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1));
            $sha = hash_file('sha256', $item->getPathname());
            self::assertIsString($sha);
            $digests[$rel] = $sha;
        }
        ksort($digests, SORT_STRING);

        return $digests;
    }

    private function buildFixtureRepo(string $repo): void
    {
        $this->writeJson($repo.'/core/kernel/composer.json', [
            'name' => 'flexcms/kernel',
            'license' => 'MIT',
            'extra' => ['flexcms' => ['layer' => 'foundation']],
        ]);
        $this->writeFile($repo.'/core/kernel/src/A.php', "<?php\n");
        $this->writeJson($repo.'/packages/bundle/composer.json', [
            'name' => 'flexcms/bundle',
            'license' => 'proprietary',
            'require' => ['flexcms/kernel' => '2.0.0'],
            'extra' => ['flexcms' => ['layer' => 'cms']],
        ]);
        $this->writeFile($repo.'/packages/bundle/src/B.php', "<?php\n");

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

        $proc = proc_open(['git', '-C', $repo, 'init', '-b', 'main'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc));

        foreach ([
            ['config', 'user.email', 'test@example.com'],
            ['config', 'user.name', 'Test'],
            ['add', '-A'],
            ['commit', '-m', 'init'],
        ] as $args) {
            $p = proc_open(array_merge(['git', '-C', $repo], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ps);
            self::assertIsResource($p);
            fclose($ps[0]);
            stream_get_contents($ps[1]);
            stream_get_contents($ps[2]);
            fclose($ps[1]);
            fclose($ps[2]);
            self::assertSame(0, proc_close($p));
        }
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
}
