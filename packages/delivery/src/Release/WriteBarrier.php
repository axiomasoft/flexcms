<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Release\Data\PauseEvidence;
use FlexCMS\Delivery\Release\Data\ReadyEvidence;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class WriteBarrier
{
    public const string ENV_BARRIER_FILE = 'FLEXCMS_WRITE_BARRIER_FILE';

    /**
     * Durable write barrier outside the release tree. Survives CLI restart.
     *
     * Strictly fail-closed: both active-transaction and active-worker probes MUST be provided
     * and MUST positively confirm 0 active writers/workers; otherwise `paused` is false and
     * the barrier file remains in place so no switch or schema change can proceed.
     *
     * @param  ?callable(): int  $countActiveTransactions
     * @param  ?callable(): int  $countActiveWorkers
     */
    public function pause(
        ReleaseIntent $intent,
        ?callable $countActiveTransactions = null,
        ?callable $countActiveWorkers = null,
    ): PauseEvidence {
        $dir = dirname($intent->barrierFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $payload = CanonicalJson::encode([
            'format' => 'write-barrier.v1',
            'installationId' => $intent->installationId,
            'operationId' => $intent->operationId,
            'paused' => true,
            'pausedAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
        ])."\n";

        $tmp = $intent->barrierFile.'.tmp.'.(getmypid() ?: 0).'.'.bin2hex(random_bytes(4));
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            throw new ReleaseException('write_barrier', 'barrier_write_failed', 'Unable to open write barrier temp file.');
        }
        fwrite($fp, $payload);
        fflush($fp);
        fsync($fp);
        fclose($fp);
        chmod($tmp, 0600);
        if (! rename($tmp, $intent->barrierFile)) {
            @unlink($tmp);
            throw new ReleaseException('write_barrier', 'barrier_rename_failed', 'Unable to atomically persist write barrier.');
        }

        if (! $this->isPaused($intent->barrierFile)) {
            throw new ReleaseException('write_barrier', 'barrier_unconfirmed', 'Write barrier file verification failed after persist.');
        }

        if ($countActiveTransactions === null) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: -1,
                activeWorkers: -1,
                reasonCode: 'missing_active_transaction_probe',
            );
        }

        if ($countActiveWorkers === null) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: -1,
                activeWorkers: -1,
                reasonCode: 'missing_active_worker_probe',
            );
        }

        try {
            $activeTx = $countActiveTransactions();
            $activeWorkers = $countActiveWorkers();
        } catch (\Throwable) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: -1,
                activeWorkers: -1,
                reasonCode: 'writer_probe_failed',
            );
        }

        if (! is_int($activeTx) || $activeTx < 0 || ! is_int($activeWorkers) || $activeWorkers < 0) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: is_int($activeTx) ? $activeTx : -1,
                activeWorkers: is_int($activeWorkers) ? $activeWorkers : -1,
                reasonCode: 'writer_probe_invalid',
            );
        }

        if ($activeTx > 0 || $activeWorkers > 0) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: $activeTx,
                activeWorkers: $activeWorkers,
                reasonCode: $activeTx > 0 ? 'active_transactions_remaining' : 'active_workers_remaining',
            );
        }

        if (! $this->isPaused($intent->barrierFile)) {
            throw new ReleaseException('write_barrier', 'barrier_unconfirmed', 'Write barrier file verification failed after writer drain.');
        }

        return new PauseEvidence(
            paused: true,
            barrierFile: $intent->barrierFile,
            operationId: $intent->operationId,
            pausedAt: $now,
            activeTransactions: 0,
            activeWorkers: 0,
            reasonCode: 'paused',
        );
    }

    public function resume(ReadyEvidence $ready, string $barrierFile): void
    {
        if (! $ready->ready) {
            throw new ReleaseException(
                'write_barrier',
                'cannot_resume_unready',
                'Refusing to lift write barrier without verified ReadyEvidence.',
                ['reasonCode' => $ready->reasonCode],
            );
        }
        if (is_file($barrierFile) && ! @unlink($barrierFile)) {
            throw new ReleaseException('write_barrier', 'barrier_remove_failed', 'Unable to lift write barrier file.');
        }
    }

    public function resolveBarrierFile(?string $barrierFile = null): ?string
    {
        if ($barrierFile !== null && trim($barrierFile) !== '') {
            return trim($barrierFile);
        }
        $env = getenv(self::ENV_BARRIER_FILE);
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }

        return null;
    }

    /**
     * Fail-closed check for HTTP/CLI/worker write paths.
     * Returns true whenever a configured barrier file exists (including corrupt, unreadable, or symlinked files).
     */
    public function isWriteBlocked(?string $barrierFile = null): bool
    {
        $path = $this->resolveBarrierFile($barrierFile);
        if ($path === null) {
            return false;
        }
        clearstatcache(true, $path);
        if (! file_exists($path) && ! is_link($path)) {
            return false;
        }
        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            return true;
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            return true;
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ($data['format'] ?? null) !== 'write-barrier.v1') {
            return true;
        }

        return ($data['paused'] ?? true) !== false;
    }

    /**
     * Fail-closed write gate for HTTP/CLI/worker write paths.
     *
     * @throws ReleaseException
     */
    public function assertWritable(?string $barrierFile = null): void
    {
        $path = $this->resolveBarrierFile($barrierFile);
        if ($path !== null && $this->isWriteBlocked($path)) {
            throw new ReleaseException(
                'write_barrier',
                'write_barrier_active',
                'Write operation rejected while release write barrier is active.',
                ['barrierFile' => $path],
            );
        }
    }

    public function isPaused(string $barrierFile): bool
    {
        clearstatcache(true, $barrierFile);
        if (! is_file($barrierFile) || is_link($barrierFile) || ! is_readable($barrierFile)) {
            return false;
        }
        $raw = @file_get_contents($barrierFile);
        if (! is_string($raw)) {
            return false;
        }
        $data = json_decode($raw, true);

        return is_array($data) && ($data['format'] ?? null) === 'write-barrier.v1' && ($data['paused'] ?? false) === true;
    }
}
