<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\System\Release\Data\PointerState;
use FlexCMS\System\Release\Data\ProcessReport;
use FlexCMS\System\Release\Data\ReadyEvidence;
use FlexCMS\System\Release\Data\ReleaseIntent;
use FlexCMS\System\Release\WriteBarrier;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use PHPUnit\Framework\TestCase;

final class WriteBarrierTest extends TestCase
{
    public function test_pause_fails_closed_when_writers_active_and_resumes_only_when_ready(): void
    {
        $dir = sys_get_temp_dir().'/flexcms_wb_'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $barrierFile = $dir.'/write-barrier.json';
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));

        try {
            $intent = new ReleaseIntent(
                installationId: '01950000-0000-7000-8000-000000000001',
                operationId: '01950000-0000-7000-8000-000000000002',
                product: 'flexcms',
                profile: 'cms',
                previousReleaseId: 'b0',
                previousManifestPath: $dir.'/prev.json',
                previousBaseManifestPath: null,
                previousTreeDir: $dir.'/releases/b0',
                targetReleaseId: 'b1',
                targetManifestPath: $dir.'/manifest.json',
                targetBaseManifestPath: null,
                targetTreeDir: $dir.'/releases/b1',
                schemaPlanDigest: str_repeat('a', 64),
                targetSchemaVersion: 1,
                currentLink: $dir.'/current',
                lockDir: $dir.'/lock',
                journalDir: $dir.'/journal',
                barrierFile: $barrierFile,
                fallbackDir: $dir.'/fallback',
                trustRoots: new TrustRoots(
                    version: 1,
                    rootKid: 'k',
                    rootPublicKeyB64: $pubB64,
                    trustSetDigest: str_repeat('0', 64),
                    keys: [],
                ),
                platform: ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'],
                now: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            );

            $barrier = new WriteBarrier;
            $active = $barrier->pause($intent, static fn (): int => 1, static fn (): int => 0);
            self::assertFalse($active->paused);
            self::assertTrue($barrier->isWriteBlocked($barrierFile));

            $paused = $barrier->pause($intent, static fn (): int => 0, static fn (): int => 0);
            self::assertTrue($paused->paused);
            self::assertTrue($barrier->isWriteBlocked($barrierFile));

            $ready = new ReadyEvidence(
                ready: true,
                releaseId: 'b1',
                schemaVersion: 1,
                pointer: new PointerState($dir.'/current', $dir.'/releases/b1', 'b1', true),
                processes: new ProcessReport(true, 'b1', [], [], true),
                probes: ['http' => true],
            );
            $barrier->resume($ready, $barrierFile);
            self::assertFalse($barrier->isWriteBlocked($barrierFile));
        } finally {
            @unlink($barrierFile);
            @rmdir($dir);
        }
    }
}
