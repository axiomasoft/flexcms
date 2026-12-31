<?php

declare(strict_types=1);

namespace Flex\System\Release;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Support\AtomicFile;
use Flex\System\Release\Data\PauseEvidence;
use Flex\System\Release\Data\ReadyEvidence;
use Flex\System\Release\Data\ReleaseIntent;
use Flex\Trust\Verify\CanonicalJson;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

final class WriteBarrier
{
    public const string ENV_BARRIER_FILE = 'FLEXCMS_WRITE_BARRIER_FILE';

    private int $inFlightHttpWrites = 0;

    public function __construct(
        private readonly ?string $configuredBarrierFile = null,
        private readonly ?bool $failClosedWhenUnconfigured = null,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function trackInFlightHttpWrite(Closure $work): mixed
    {
        $this->inFlightHttpWrites++;
        try {
            return $work();
        } finally {
            $this->inFlightHttpWrites = max(0, $this->inFlightHttpWrites - 1);
        }
    }

    public function inFlightHttpWrites(): int
    {
        return $this->inFlightHttpWrites;
    }

    public function resetInFlightHttpWrites(): void
    {
        $this->inFlightHttpWrites = 0;
    }

    /**
     * Durable write barrier outside the release tree. Survives CLI restart.
     *
     * Strictly fail-closed: both active-transaction and active-worker probes MUST be provided
     * and MUST positively confirm 0 active writers/workers; otherwise `paused` is false and
     * the barrier file remains in place so no switch or schema change can proceed.
     *
     * @param  ?callable(): int  $countActiveTransactions
     * @param  ?callable(): int  $countActiveWorkers
     * @param  ?callable(): int  $countInFlightRequests
     */
    public function pause(
        ReleaseIntent $intent,
        ?callable $countActiveTransactions = null,
        ?callable $countActiveWorkers = null,
        ?callable $countInFlightRequests = null,
    ): PauseEvidence {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $payload = CanonicalJson::encode([
            'format' => 'write-barrier.v1',
            'installationId' => $intent->installationId,
            'operationId' => $intent->operationId,
            'paused' => true,
            'pausedAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
        ])."\n";

        try {
            AtomicFile::write(
                path: $intent->barrierFile,
                contents: $payload,
                fileMode: 0600,
                dirMode: 0700,
            );
        } catch (RuntimeException $e) {
            throw new ReleaseException('write_barrier', 'barrier_write_failed', 'Unable to atomically persist write barrier.', [], $e);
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
            $inFlight = $countInFlightRequests !== null ? $countInFlightRequests() : 0;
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

        if ($activeTx < 0 || $activeWorkers < 0 || $inFlight < 0) {
            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: $activeTx,
                activeWorkers: $activeWorkers,
                reasonCode: 'writer_probe_invalid',
            );
        }

        if ($activeTx > 0 || $activeWorkers > 0 || $inFlight > 0) {
            $reasonCode = $activeTx > 0
                ? 'active_transactions_remaining'
                : ($activeWorkers > 0 ? 'active_workers_remaining' : 'in_flight_requests_remaining');

            return new PauseEvidence(
                paused: false,
                barrierFile: $intent->barrierFile,
                operationId: $intent->operationId,
                pausedAt: $now,
                activeTransactions: $activeTx,
                activeWorkers: $activeWorkers,
                reasonCode: $reasonCode,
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
        if ($this->configuredBarrierFile !== null && trim($this->configuredBarrierFile) !== '') {
            return trim($this->configuredBarrierFile);
        }
        $container = Container::getInstance();
        if ($container->bound('config')) {
            $config = $container->make('config');
            foreach (['runtime.release.write_barrier_file', 'flexcms.release.write_barrier_file'] as $key) {
                $value = $config->get($key);
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        }
        $env = getenv(self::ENV_BARRIER_FILE);
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }

        return null;
    }

    /**
     * Fail-closed check for HTTP/CLI/worker write paths.
     * Returns true whenever a configured barrier file exists (including corrupt, unreadable, or symlinked files),
     * or when unconfigured in production.
     */
    public function isWriteBlocked(?string $barrierFile = null): bool
    {
        $path = $this->resolveBarrierFile($barrierFile);
        if ($path === null) {
            return $this->shouldFailClosedWhenUnconfigured();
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
        if ($path === null) {
            if ($this->shouldFailClosedWhenUnconfigured()) {
                throw new ReleaseException(
                    'write_barrier',
                    'write_barrier_unconfigured',
                    'Write operation rejected because release write barrier path is unconfigured in production.',
                );
            }

            return;
        }
        if ($this->isWriteBlocked($path)) {
            throw new ReleaseException(
                'write_barrier',
                'write_barrier_active',
                'Write operation rejected while release write barrier is active.',
                ['barrierFile' => $path],
            );
        }
    }

    /** @phpstan-impure */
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

    private function shouldFailClosedWhenUnconfigured(): bool
    {
        if ($this->failClosedWhenUnconfigured !== null) {
            return $this->failClosedWhenUnconfigured;
        }
        $container = Container::getInstance();

        return $container instanceof Application && $container->bound('env') && $container->environment('production');
    }
}
