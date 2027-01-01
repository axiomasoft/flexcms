<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Setup\Config\DeploymentSection;
use Flex\System\Release\Data\PointerState;
use Flex\System\Release\Data\ProcessReport;
use Flex\System\Release\Data\ReadyEvidence;
use Flex\System\Release\Data\ReleaseIntent;
use Flex\System\Release\ReleaseException;
use Flex\System\Release\WriteBarrier;
use Flex\System\SystemServiceProvider;
use Flex\Trust\Verify\Data\TrustRoots;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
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

    public function test_resolves_from_config_and_fails_closed_in_production_when_unconfigured(): void
    {
        $prevContainer = Container::getInstance();
        $dir = sys_get_temp_dir().'/flexcms_wb_cfg_'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $barrierFile = $dir.'/write-barrier.json';
        file_put_contents($barrierFile, json_encode(['format' => 'write-barrier.v1', 'paused' => true], JSON_THROW_ON_ERROR));

        try {
            $app = new Application(dirname(__DIR__, 3));
            $app->instance('env', 'production');
            $app->instance('config', new ConfigRepository([
                'flexcms' => ['deployment' => ['write_barrier_file' => '']],
            ]));
            Container::setInstance($app);

            Configuration::register($app, new DeploymentSection);
            (new SystemServiceProvider($app))->register();
            $barrier = $app->make(WriteBarrier::class);
            self::assertTrue($barrier->isWriteBlocked());
            try {
                $barrier->assertWritable();
                self::fail('Expected ReleaseException when barrier file is unconfigured in production.');
            } catch (ReleaseException $e) {
                self::assertSame('write_barrier_unconfigured', $e->reasonCode);
            }

            $app = new Application(dirname(__DIR__, 3));
            $app->instance('env', 'production');
            $app->instance('config', new ConfigRepository([
                'flexcms' => ['deployment' => ['write_barrier_file' => $barrierFile]],
            ]));
            Configuration::register($app, new DeploymentSection);
            (new SystemServiceProvider($app))->register();
            $barrier = $app->make(WriteBarrier::class);
            self::assertSame($barrierFile, $barrier->resolveBarrierFile());
            self::assertTrue($barrier->isWriteBlocked());
            try {
                $barrier->assertWritable();
                self::fail('Expected ReleaseException when barrier file is active.');
            } catch (ReleaseException $e) {
                self::assertSame('write_barrier_active', $e->reasonCode);
            }
        } finally {
            Container::setInstance($prevContainer);
            @unlink($barrierFile);
            @rmdir($dir);
        }
    }

    public function test_in_flight_http_write_blocks_transaction_beginning_after_pause(): void
    {
        $prevContainer = Container::getInstance();
        $dir = sys_get_temp_dir().'/flexcms_wb_race_'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $barrierFile = $dir.'/write-barrier.json';

        try {
            $app = new Application(dirname(__DIR__, 3));
            $barrier = new WriteBarrier($barrierFile);
            $app->instance(WriteBarrier::class, $barrier);
            Container::setInstance($app);

            $dispatcher = new Dispatcher($app);
            $dispatcher->listen(TransactionBeginning::class, static function (): void {
                $container = Container::getInstance();
                if (! $container->resolved(WriteBarrier::class)) {
                    return;
                }
                $b = $container->make(WriteBarrier::class);
                if ($b->inFlightHttpWrites() > 0) {
                    $b->assertWritable();
                }
            });

            $conn = self::createStub(Connection::class);

            // Barrier becomes active while an HTTP write request is already past middleware.
            file_put_contents($barrierFile, json_encode(['format' => 'write-barrier.v1', 'paused' => true], JSON_THROW_ON_ERROR));

            // Outside in-flight HTTP write (e.g. CLI ApplySchema), TransactionBeginning is allowed.
            $dispatcher->dispatch(new TransactionBeginning($conn));
            self::assertSame(0, $barrier->inFlightHttpWrites());

            try {
                $barrier->trackInFlightHttpWrite(static function () use ($dispatcher, $conn): void {
                    $dispatcher->dispatch(new TransactionBeginning($conn));
                });
                self::fail('Expected ReleaseException when TransactionBeginning fires inside an in-flight HTTP write after pause.');
            } catch (ReleaseException $e) {
                self::assertSame('write_barrier_active', $e->reasonCode);
            }
            self::assertSame(0, $barrier->inFlightHttpWrites());
        } finally {
            Container::setInstance($prevContainer);
            @unlink($barrierFile);
            @rmdir($dir);
        }
    }
}
