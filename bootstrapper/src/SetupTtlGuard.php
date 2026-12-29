<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper;

final readonly class SetupTtlGuard
{
    public const int DEFAULT_TTL_SECONDS = 1800;

    public function __construct(
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    public function isExpired(int $createdAt, int $now): bool
    {
        return $now < $createdAt || ($now - $createdAt) >= $this->ttlSeconds;
    }

    public function enforceOrDelete(string $scriptPath, int $createdAt, ?int $now = null): void
    {
        $current = $now ?? time();
        if (! $this->isExpired($createdAt, $current)) {
            return;
        }

        if (is_file($scriptPath) || is_link($scriptPath)) {
            @unlink($scriptPath);
        }

        throw new BootstrapException(
            stage: 'ttl',
            errorCode: 'setup_ttl_expired',
            message: 'Standalone installer exceeded the 30-minute TTL and has been removed.',
            operatorAction: 'generate_fresh_setup_artifact',
        );
    }
}
