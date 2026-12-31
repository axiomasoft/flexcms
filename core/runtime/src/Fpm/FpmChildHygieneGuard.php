<?php

declare(strict_types=1);

namespace Flex\Runtime\Fpm;

use FilesystemIterator;
use Illuminate\Contracts\Container\Container;
use PDO;
use PDOException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Enforces reused PHP-FPM child hygiene invariants at request boundaries:
 * - No open Laravel or raw PDO transactions at exit.
 * - No persistent PDO (PDO::ATTR_PERSISTENT=false) or persistent Redis clients.
 * - Process cwd and umask restored to request-start baseline (any uncleaned drift poisons child).
 * - Only the temp directory created for the current request is recursively removed.
 * - No unscoped tenant/scope entries left in APCu/static/shared caches without (tenant, generation) key.
 */
final class FpmChildHygieneGuard
{
    private const string DEFAULT_SCOPED_KEY_PATTERN = '/\A[a-z0-9_.:-]+:(?:t|tenant):[^:]+:(?:g|gen|generation):[^:]+:/i';

    private static ?string $lastCleanApcuSignature = null;

    private string $tmpBaseDir;

    private ?string $baselineCwd = null;

    private ?int $baselineUmask = null;

    private ?string $requestTmpDir = null;

    public function __construct(?string $tmpBaseDir = null)
    {
        $base = $tmpBaseDir !== null && $tmpBaseDir !== ''
            ? $tmpBaseDir
            : sys_get_temp_dir();

        $resolvedBase = realpath($base);
        $this->tmpBaseDir = rtrim($resolvedBase !== false ? $resolvedBase : $base, '/');
        $this->captureProcessBaseline();
    }

    /**
     * Captures fresh request-start cwd and umask, and allocates an isolated per-request temp directory.
     */
    public function beginRequest(): string
    {
        if ($this->requestTmpDir !== null && is_dir($this->requestTmpDir)) {
            $this->removeOwnedTmpDir($this->requestTmpDir);
        }

        $this->captureProcessBaseline();
        $this->requestTmpDir = $this->allocateRequestTmpDir();

        return $this->requestTmpDir;
    }

    /**
     * Returns the active per-request temp directory, allocating it if beginRequest() was not called yet.
     */
    public function requestTmpDir(): string
    {
        if ($this->requestTmpDir === null) {
            $this->requestTmpDir = $this->allocateRequestTmpDir();
        }

        return $this->requestTmpDir;
    }

    public function baselineCwd(): ?string
    {
        return $this->baselineCwd;
    }

    public function baselineUmask(): ?int
    {
        return $this->baselineUmask;
    }

    /**
     * Clears framework-resident request state (auth guards, session stores, scoped container instances)
     * without eagerly instantiating unresolved managers on stateless requests.
     */
    public function resetFrameworkState(Container $container): void
    {
        if ($container->resolved('auth')) {
            $container->make('auth')->forgetGuards();
        }

        if ($container->resolved('session')) {
            $session = $container->make('session');
            foreach ($session->getDrivers() as $driver) {
                if (is_object($driver)) {
                    if (method_exists($driver, 'flush')) {
                        $driver->flush();
                    }
                    if (method_exists($driver, 'setId')) {
                        $driver->setId(null);
                    }
                    if (method_exists($driver, 'setExists')) {
                        $driver->setExists(false);
                    }
                }
            }
            $session->forgetDrivers();
        }

        if ($container instanceof \Illuminate\Container\Container) {
            $container->forgetScopedInstances();
        }
    }

    /**
     * Restores cwd/umask and removes only this request's temp directory without running poison assertions.
     * Used only when an upstream fatal runtime exception (RuntimePoisoned/FrameLeak) is already propagating.
     */
    public function cleanupRequestArtifactsOnly(): void
    {
        $this->restoreProcessState();
        if ($this->requestTmpDir !== null) {
            $dir = $this->requestTmpDir;
            $this->requestTmpDir = null;
            $this->removeOwnedTmpDir($dir);
        }
    }

    /**
     * Verifies every reused-child hygiene invariant, always restoring cwd/umask and removing
     * the per-request temp directory. Throws ChildHygienePoisonException on any violation.
     *
     * @param  array<int|string, object>  $connections  Laravel Connection instances or raw PDO handles
     * @param  array<int|string, object|array<string, mixed>>  $redisClients  Redis client objects or config arrays
     * @param  callable(): bool  $hasUnscopedCacheEntry  Returns true if unscoped tenant/scope cache state exists
     *
     * @throws ChildHygienePoisonException
     */
    public function assertCleanExit(
        array $connections,
        array $redisClients,
        callable $hasUnscopedCacheEntry,
    ): void {
        /** @var list<string> $violations */
        $violations = [];

        try {
            $this->inspectDatabaseConnections($connections, $violations);
            $this->inspectRedisClients($redisClients, $violations);
            $this->inspectProcessState($violations);

            try {
                if ($hasUnscopedCacheEntry()) {
                    $violations[] = 'Unscoped tenant/scope cache entry detected without (tenant, generation) key.';
                }
            } catch (Throwable $cacheError) {
                $violations[] = 'Unscoped cache verification failed: '.$cacheError->getMessage();
            }
        } finally {
            $this->restoreProcessState();

            if ($this->requestTmpDir !== null) {
                $dir = $this->requestTmpDir;
                $this->requestTmpDir = null;
                if (! $this->removeOwnedTmpDir($dir)) {
                    $violations[] = sprintf('Failed to remove per-request temp directory "%s".', $dir);
                }
            }
        }

        if ($violations !== []) {
            throw new ChildHygienePoisonException(
                'FPM child hygiene violation: '.implode('; ', $violations),
                $violations,
            );
        }
    }

    /**
     * Returns true when a cache key contains an explicit (tenant, generation) scope binding.
     */
    public static function isScopedCacheKey(
        string $key,
        string $pattern = self::DEFAULT_SCOPED_KEY_PATTERN,
    ): bool {
        return preg_match($pattern, $key) === 1;
    }

    public static function resetApcuSnapshotCache(): void
    {
        self::$lastCleanApcuSignature = null;
    }

    /**
     * Scans live APCu user entries (when APCu is enabled) and returns true if any entry
     * lacks an explicit (tenant, generation) key and is not on the explicit shared allowlist.
     *
     * @param  list<string>  $allowedSharedPrefixes
     */
    public static function detectUnscopedApcuEntries(
        array $allowedSharedPrefixes = [],
        string $scopedKeyPattern = self::DEFAULT_SCOPED_KEY_PATTERN,
    ): bool {
        if (! function_exists('apcu_enabled') || ! apcu_enabled() || ! function_exists('apcu_cache_info')) {
            return false;
        }

        $summary = apcu_cache_info(true);
        if (! is_array($summary)) {
            return false;
        }

        $numEntries = is_int($summary['num_entries'] ?? null) ? $summary['num_entries'] : 0;
        if ($numEntries === 0) {
            self::$lastCleanApcuSignature = null;

            return false;
        }

        $memSize = is_int($summary['mem_size'] ?? null) ? $summary['mem_size'] : 0;
        $numInserts = is_int($summary['num_inserts'] ?? null) ? $summary['num_inserts'] : 0;
        $signature = hash('sha256', implode('|', [
            (string) $numEntries,
            (string) $memSize,
            (string) $numInserts,
            $scopedKeyPattern,
            implode("\0", $allowedSharedPrefixes),
        ]));
        if (self::$lastCleanApcuSignature === $signature) {
            return false;
        }

        $info = apcu_cache_info(false);
        if (! is_array($info)) {
            return false;
        }

        $entries = $info['cache_list'] ?? [];
        if (! is_array($entries)) {
            return false;
        }

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $key = $entry['info'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }
            $allowed = false;
            foreach ($allowedSharedPrefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($key, $prefix)) {
                    $allowed = true;
                    break;
                }
            }
            if ($allowed) {
                continue;
            }
            if (! self::isScopedCacheKey($key, $scopedKeyPattern)) {
                self::$lastCleanApcuSignature = null;

                return true;
            }
        }

        self::$lastCleanApcuSignature = $signature;

        return false;
    }

    private function captureProcessBaseline(): void
    {
        $cwd = getcwd();
        $this->baselineCwd = $cwd !== false ? $cwd : null;
        $this->baselineUmask = umask();
    }

    private function allocateRequestTmpDir(): string
    {
        $pid = getmypid();
        $suffix = ($pid !== false ? (string) $pid : '0').'-'.bin2hex(random_bytes(8));
        $dir = $this->tmpBaseDir.'/fpm-req-'.$suffix;

        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new ChildHygienePoisonException(
                sprintf('Unable to create per-request temp directory "%s".', $dir),
                ['Unable to create per-request temp directory.'],
            );
        }

        $resolved = realpath($dir);

        return $resolved !== false ? $resolved : $dir;
    }

    /**
     * @param  array<int|string, object>  $connections
     * @param  list<string>  $violations
     */
    private function inspectDatabaseConnections(array $connections, array &$violations): void
    {
        /** @var array<int, array{string, PDO}> $rawHandles */
        $rawHandles = [];

        foreach ($connections as $name => $connection) {
            $label = (string) $name;

            if ($connection instanceof PDO) {
                $rawHandles[spl_object_id($connection)] = [$label, $connection];

                continue;
            }

            if (method_exists($connection, 'transactionLevel')) {
                $rawLevel = $connection->transactionLevel();
                $level = is_int($rawLevel) ? $rawLevel : 0;
                if ($level !== 0) {
                    $violations[] = sprintf('Database connection [%s] has open Laravel transactionLevel=%d.', $label, $level);
                }
            }

            if (method_exists($connection, 'getConfig')) {
                $options = $connection->getConfig('options');
                if (is_array($options) && self::isTruthyFlag($options[PDO::ATTR_PERSISTENT] ?? false)) {
                    $violations[] = sprintf('Database connection [%s] configures PDO::ATTR_PERSISTENT=true.', $label);
                }
            }

            $candidates = [];
            if (method_exists($connection, 'getRawPdo')) {
                $candidates[] = $connection->getRawPdo();
            } elseif (method_exists($connection, 'getPdo')) {
                $candidates[] = $connection->getPdo();
            }
            if (method_exists($connection, 'getRawReadPdo')) {
                $candidates[] = $connection->getRawReadPdo();
            }

            foreach ($candidates as $pdo) {
                if ($pdo instanceof PDO) {
                    $rawHandles[spl_object_id($pdo)] = [$label, $pdo];
                }
            }
        }

        foreach ($rawHandles as [$label, $pdo]) {
            if ($pdo->inTransaction()) {
                $violations[] = sprintf('Raw PDO connection [%s] has an open transaction at request exit.', $label);
            }

            try {
                $persistent = $pdo->getAttribute(PDO::ATTR_PERSISTENT);
                if (self::isTruthyFlag($persistent)) {
                    $violations[] = sprintf('Raw PDO connection [%s] has PDO::ATTR_PERSISTENT=true.', $label);
                }
            } catch (PDOException) {
                // Driver does not expose ATTR_PERSISTENT on this handle; options check above still applies.
            }
        }
    }

    /**
     * @param  array<int|string, object|array<string, mixed>>  $redisClients
     * @param  list<string>  $violations
     */
    private function inspectRedisClients(array $redisClients, array &$violations): void
    {
        foreach ($redisClients as $name => $client) {
            $label = (string) $name;
            if ($this->isPersistentRedisClient($client)) {
                $violations[] = sprintf('Redis client [%s] uses a persistent connection.', $label);
            }
        }
    }

    /**
     * @param  object|array<string, mixed>  $client
     */
    private function isPersistentRedisClient(object|array $client): bool
    {
        if (is_array($client)) {
            if (self::isTruthyFlag($client['persistent'] ?? false)) {
                return true;
            }
            $persistentId = $client['persistent_id'] ?? null;

            return is_string($persistentId) && $persistentId !== '';
        }

        if (method_exists($client, 'getPersistentID')) {
            $persistentId = $client->getPersistentID();
            if (is_string($persistentId) && $persistentId !== '') {
                return true;
            }
        }

        if (method_exists($client, 'isPersistent') && $client->isPersistent() === true) {
            return true;
        }

        if (method_exists($client, 'getConfig')) {
            $cfg = $client->getConfig();
            if (is_array($cfg) && $this->isPersistentRedisClient($cfg)) {
                return true;
            }
        }

        if (method_exists($client, 'client')
            && (new \ReflectionMethod($client, 'client'))->getNumberOfRequiredParameters() === 0) {
            $inner = $client->client();
            if (is_object($inner) && $inner !== $client && $this->isPersistentRedisClient($inner)) {
                return true;
            }
        }

        if (method_exists($client, 'getConnection')) {
            $conn = $client->getConnection();
            if (is_object($conn) && method_exists($conn, 'getParameters')) {
                $params = $conn->getParameters();
                if (is_object($params) && method_exists($params, 'toArray')) {
                    $arr = $params->toArray();
                    if (is_array($arr) && $this->isPersistentRedisClient($arr)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $violations
     */
    private function inspectProcessState(array &$violations): void
    {
        $currentCwd = getcwd();
        if ($this->baselineCwd !== null && ($currentCwd === false || $currentCwd !== $this->baselineCwd)) {
            $violations[] = sprintf(
                'Process cwd mutated during request (expected "%s", actual "%s").',
                $this->baselineCwd,
                $currentCwd === false ? '<unavailable>' : $currentCwd,
            );
        }

        $currentUmask = umask();
        if ($this->baselineUmask !== null && $currentUmask !== $this->baselineUmask) {
            $violations[] = sprintf(
                'Process umask mutated during request (expected %04o, actual %04o).',
                $this->baselineUmask,
                $currentUmask,
            );
        }
    }

    private function restoreProcessState(): void
    {
        if ($this->baselineUmask !== null) {
            umask($this->baselineUmask);
        }

        if ($this->baselineCwd !== null && is_dir($this->baselineCwd)) {
            chdir($this->baselineCwd);
        }
    }

    private function removeOwnedTmpDir(string $dir): bool
    {
        if (! file_exists($dir) && ! is_link($dir)) {
            return true;
        }

        $resolved = realpath($dir);
        $basePrefix = $this->tmpBaseDir.'/';
        if ($resolved === false || ! str_starts_with($resolved, $basePrefix) || $resolved === $this->tmpBaseDir) {
            return false;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                if ($item->isLink() || ! $item->isDir()) {
                    if (! unlink($path)) {
                        return false;
                    }
                } else {
                    if (! rmdir($path)) {
                        return false;
                    }
                }
            }

            return rmdir($resolved);
        } catch (Throwable) {
            return false;
        }
    }

    private static function isTruthyFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
