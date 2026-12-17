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
    /**
     * Durable write barrier outside the release tree. Survives CLI restart.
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

        $activeTx = $countActiveTransactions !== null ? $countActiveTransactions() : 0;
        $activeWorkers = $countActiveWorkers !== null ? $countActiveWorkers() : 0;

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
            throw new ReleaseException('write_barrier', 'barrier_unconfirmed', 'Write barrier file verification failed after persist.');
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

    public function isPaused(string $barrierFile): bool
    {
        if (! is_file($barrierFile) || is_link($barrierFile)) {
            return false;
        }
        $raw = (string) file_get_contents($barrierFile);
        $data = json_decode($raw, true);

        return is_array($data) && ($data['format'] ?? null) === 'write-barrier.v1' && ($data['paused'] ?? false) === true;
    }
}
