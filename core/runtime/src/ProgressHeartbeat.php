<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use Closure;
use InvalidArgumentException;
use RuntimeException;

final readonly class ProgressHeartbeat
{
    /** @var Closure(): int */
    private Closure $monotonicNs;

    /** @var Closure(): string */
    private Closure $bootId;

    /**
     * @param  (Closure(): int)|null  $monotonicNs
     * @param  (Closure(): string)|null  $bootId
     */
    public function __construct(
        private string $directory,
        ?Closure $monotonicNs = null,
        ?Closure $bootId = null,
    ) {
        $this->monotonicNs = $monotonicNs ?? static fn (): int => (int) hrtime(true);
        $this->bootId = $bootId ?? static function (): string {
            $raw = @file_get_contents('/proc/sys/kernel/random/boot_id');

            return is_string($raw) && $raw !== '' ? trim($raw) : 'unknown';
        };
    }

    public function mark(string $role): void
    {
        $file = $this->file($role);
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('Cannot create progress heartbeat directory.');
        }
        $payload = json_encode([
            'boot_id' => ($this->bootId)(),
            'monotonic_ns' => ($this->monotonicNs)(),
        ], JSON_THROW_ON_ERROR);
        $tmp = $file.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false || ! @rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write progress heartbeat.');
        }
    }

    public function isFresh(string $role, int $maxAgeSeconds = 120): bool
    {
        $raw = @file_get_contents($this->file($role));
        if (! is_string($raw) || $raw === '') {
            return false;
        }
        $data = json_decode($raw, true);
        $currentBoot = ($this->bootId)();
        if ($currentBoot === '' || ! is_array($data) || ! is_int($data['monotonic_ns'] ?? null) || ($data['boot_id'] ?? null) !== $currentBoot) {
            return false;
        }
        $deltaNs = ($this->monotonicNs)() - $data['monotonic_ns'];

        return $maxAgeSeconds >= 0 && $deltaNs >= 0 && $deltaNs <= $maxAgeSeconds * 1_000_000_000;
    }

    private function file(string $role): string
    {
        if (preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $role) !== 1) {
            throw new InvalidArgumentException('Invalid heartbeat role.');
        }

        return $this->directory.'/'.$role;
    }
}
