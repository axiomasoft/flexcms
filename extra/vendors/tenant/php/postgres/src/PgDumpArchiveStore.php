<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Closure;
use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;
use SensitiveParameter;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Exceptions\ArchiveUnverified;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Lifecycle\CatalogPayloadDecoder;
use Throwable;

/** Archive store backed by native pg_dump/pg_restore with a durable manifest that is verified before every restore. */
#[Api(since: '1.0')]
final readonly class PgDumpArchiveStore implements ArchiveStore
{
    private const int MAX_STDERR_BYTES = 65536;

    /** @param Closure(object): array<string, mixed> $managementRoute Trusted owner route, never wire input. */
    public function __construct(
        private string $root,
        private string $destinationRef,
        #[SensitiveParameter]
        private Closure $managementRoute,
        private string $pgDump,
        private int $connectTimeoutSeconds = 10,
        private int $processTimeoutSeconds = 300,
        private ?int $lockWaitTimeoutMs = null,
        private ?int $compressionLevel = null,
    ) {
        if ($connectTimeoutSeconds < 1 || $connectTimeoutSeconds > 600) {
            throw new InvalidArgumentException('pg_dump connect timeout must be between 1 and 600 seconds.');
        }
        if ($processTimeoutSeconds < 1 || $processTimeoutSeconds > 86400) {
            throw new InvalidArgumentException('pg_dump process timeout must be between 1 and 86400 seconds.');
        }
        if ($lockWaitTimeoutMs !== null && ($lockWaitTimeoutMs < 1 || $lockWaitTimeoutMs > 3600000)) {
            throw new InvalidArgumentException('pg_dump lock wait timeout must be between 1 and 3600000 milliseconds.');
        }
        if ($compressionLevel !== null && ($compressionLevel < 0 || $compressionLevel > 9)) {
            throw new InvalidArgumentException('pg_dump compression level must be between 0 and 9.');
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'root' => $this->root,
            'destinationRef' => $this->destinationRef,
            'managementRoute' => '[REDACTED]',
            'pgDump' => $this->pgDump,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'processTimeoutSeconds' => $this->processTimeoutSeconds,
            'lockWaitTimeoutMs' => $this->lockWaitTimeoutMs,
            'compressionLevel' => $this->compressionLevel,
        ];
    }

    public function write(object $resource, string $operationId, string $exportId, string $destinationRef): ArchiveManifest
    {
        $this->directory();
        if ($destinationRef !== $this->destinationRef) {
            throw new RuntimeException('Unsupported archive destination.');
        }
        $path = $this->path($exportId);
        if (file_exists($path) || file_exists($path.'.manifest')) {
            throw new RuntimeException('Original archive exists; reconcile instead of overwriting.');
        }
        $databaseName = DbRow::str($resource, 'database_name');
        $route = ($this->managementRoute)($resource);
        if (($route['database'] ?? null) !== $databaseName || ! PostgresRoute::isDirect($route)) {
            throw new RuntimeException('Archive route mismatch.');
        }
        PostgresIdentifier::assert($databaseName);
        $executable = $this->executable();
        $environment = $this->processEnvironment($route);

        $tmp = $path.'.partial.'.bin2hex(random_bytes(8));
        $manifestTmp = $path.'.manifest.partial.'.bin2hex(random_bytes(8));
        $dumpCommitted = false;

        try {
            $output = fopen($tmp, 'x');
            if ($output === false) {
                throw new RuntimeException('Archive output unavailable.');
            }
            chmod($tmp, 0600);
            try {
                $this->runPgDump($executable, $databaseName, $output, $environment);
                if (! fflush($output) || ! fsync($output)) {
                    throw new RuntimeException('Archive sync failed.');
                }
            } finally {
                fclose($output);
            }

            $sha256 = hash_file('sha256', $tmp);
            $tmpStat = stat($tmp);
            $sizeBytes = is_array($tmpStat) ? $tmpStat['size'] : false;
            if (! is_string($sha256) || ! is_int($sizeBytes)) {
                throw new RuntimeException('Archive integrity computation failed.');
            }
            $manifest = new ArchiveManifest(
                $exportId,
                $operationId,
                DbRow::str($resource, 'resource_ref'),
                DbRow::str($resource, 'incarnation'),
                DbRow::str($resource, 'route_revision'),
                DbRow::str($resource, 'recovery_generation'),
                $destinationRef,
                $sha256,
                $sizeBytes,
            );
            if (! rename($tmp, $path)) {
                throw new RuntimeException('Archive commit failed.');
            }
            $dumpCommitted = true;

            $file = fopen($manifestTmp, 'x');
            if ($file === false) {
                throw new RuntimeException('Archive manifest unavailable.');
            }
            chmod($manifestTmp, 0600);
            try {
                $bytes = json_encode(get_object_vars($manifest), JSON_THROW_ON_ERROR);
                if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                    throw new RuntimeException('Manifest sync failed.');
                }
            } finally {
                fclose($file);
            }
            if (! rename($manifestTmp, $path.'.manifest')) {
                throw new RuntimeException('Manifest commit failed.');
            }
            $directory = fopen($this->root, 'r');
            if ($directory === false) {
                throw new RuntimeException('Archive directory unavailable.');
            }
            try {
                if (! fsync($directory)) {
                    throw new RuntimeException('Archive directory sync failed.');
                }
            } finally {
                fclose($directory);
            }
            if (! $this->verifyCommittedWrite($manifest, $path, $tmpStat)) {
                throw new ArchiveUnverified('archive_unverified');
            }

            return $manifest;
        } catch (Throwable $failure) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            if (is_file($manifestTmp)) {
                @unlink($manifestTmp);
            }
            if ($dumpCommitted && ! is_file($path.'.manifest') && is_file($path)) {
                @unlink($path);
            }
            throw $failure;
        }
    }

    public function verify(ArchiveManifest $manifest): bool
    {
        return $this->verifyWithManifest($manifest, null);
    }

    public function recover(string $exportId): ?ArchiveManifest
    {
        $this->directory();
        $path = $this->path($exportId).'.manifest';
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path)) {
            return null;
        }
        $manifest = $this->recoverManifest($exportId);

        return $manifest->exportId === $exportId && $this->verifyWithManifest($manifest, $manifest) ? $manifest : null;
    }

    /** @param array<int|string, int> $expectedStat */
    private function verifyCommittedWrite(ArchiveManifest $manifest, string $path, array $expectedStat): bool
    {
        try {
            $this->directory();
            $manifestPath = $path.'.manifest';
            clearstatcache(true, $path);
            clearstatcache(true, $manifestPath);
            if ($manifest->destinationRef !== $this->destinationRef
                || is_link($path)
                || is_link($manifestPath)
                || ! is_file($path)
                || ! is_readable($path)
                || ! is_file($manifestPath)
                || ! is_readable($manifestPath)) {
                return false;
            }

            $committedStat = stat($path);
            if (! is_array($committedStat)
                || $committedStat['dev'] !== $expectedStat['dev']
                || $committedStat['ino'] !== $expectedStat['ino']
                || $committedStat['size'] !== $manifest->sizeBytes) {
                return false;
            }

            return get_object_vars($this->recoverManifest($manifest->exportId)) === get_object_vars($manifest);
        } catch (Throwable) {
            return false;
        }
    }

    private function verifyWithManifest(ArchiveManifest $manifest, ?ArchiveManifest $loadedManifest): bool
    {
        try {
            $this->directory();
            $path = $this->path($manifest->exportId);
            $manifestPath = $path.'.manifest';
            clearstatcache(true, $path);
            clearstatcache(true, $manifestPath);
            if ($manifest->destinationRef !== $this->destinationRef
                || is_link($path)
                || is_link($manifestPath)
                || ! is_file($path)
                || ! is_readable($path)
                || ! is_file($manifestPath)
                || ! is_readable($manifestPath)) {
                return false;
            }

            $persisted = $loadedManifest ?? $this->recoverManifest($manifest->exportId);
            if (get_object_vars($persisted) !== get_object_vars($manifest) || filesize($path) !== $manifest->sizeBytes) {
                return false;
            }

            $actualSha = hash_file('sha256', $path);

            return is_string($actualSha) && hash_equals($manifest->sha256, $actualSha);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  resource  $output
     * @param  array<string, string>  $environment
     */
    private function runPgDump(string $executable, string $databaseName, mixed $output, array $environment): void
    {
        clearstatcache(true, $executable);
        if (! is_file($executable) || ! is_executable($executable)) {
            throw new RuntimeException('pg_dump executable is unavailable.');
        }

        $command = [$executable, '--format=custom', '--no-owner', '--no-privileges'];
        if ($this->lockWaitTimeoutMs !== null) {
            $command[] = '--lock-wait-timeout='.$this->lockWaitTimeoutMs;
        }
        if ($this->compressionLevel !== null) {
            $command[] = '--compress='.$this->compressionLevel;
        }
        $command[] = '--dbname';
        $command[] = $databaseName;

        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $environment,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Native pg_dump failed; archive remains quarantined.');
        }

        $stderr = $pipes[2] ?? null;
        if (is_resource($stderr)) {
            stream_set_blocking($stderr, false);
        }

        $deadline = microtime(true) + (float) $this->processTimeoutSeconds;
        $capturedBytes = 0;
        $exitCode = -1;
        $timedOut = false;

        try {
            while (true) {
                if (is_resource($stderr)) {
                    $chunk = fread($stderr, 8192);
                    if (is_string($chunk) && $chunk !== '' && $capturedBytes < self::MAX_STDERR_BYTES) {
                        $capturedBytes += strlen($chunk);
                    }
                }

                $status = proc_get_status($process);
                if (! $status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    proc_terminate($process, 9);
                    break;
                }

                usleep(5000);
            }

            if (is_resource($stderr)) {
                while (! feof($stderr)) {
                    $chunk = fread($stderr, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                }
            }
        } finally {
            if (is_resource($stderr)) {
                fclose($stderr);
            }
            $closedCode = proc_close($process);
            if ($exitCode === -1) {
                $exitCode = $closedCode;
            }
        }

        if ($timedOut) {
            throw new RuntimeException('Native pg_dump timed out; archive remains quarantined.');
        }
        if ($exitCode !== 0) {
            throw new RuntimeException('Native pg_dump failed; archive remains quarantined.');
        }
    }

    private function recoverManifest(string $exportId): ArchiveManifest
    {
        return CatalogPayloadDecoder::manifest((string) file_get_contents($this->path($exportId).'.manifest'));
    }

    private function path(string $exportId): string
    {
        if (! CanonicalIntent::uuid($exportId)) {
            throw new RuntimeException('Invalid original export ID.');
        }

        return $this->root.'/'.$exportId.'.dump';
    }

    private function directory(): void
    {
        clearstatcache(true, $this->root);
        if (! is_dir($this->root) || is_link($this->root) || (fileperms($this->root) & 0077) !== 0) {
            throw new RuntimeException('Archive requires a private durable directory.');
        }
    }

    /** @param array<string, mixed> $route
     * @return array<string, string> */
    private function processEnvironment(array $route): array
    {
        $host = $route['host'] ?? null;
        $username = $route['username'] ?? null;
        $password = $route['password'] ?? null;
        $port = PostgresRoute::normalizePort($route['port'] ?? 5432);
        if (! is_string($host) || $host === ''
            || ! is_string($username) || $username === ''
            || ! is_string($password)
            || $port === null
            || preg_match('/[\x00-\x1f\x7f]/', $host) === 1
            || preg_match('/[\x00-\x1f\x7f]/', $username) === 1
            || str_contains($password, "\0")) {
            throw new RuntimeException('Archive route credentials are invalid.');
        }
        $environment = [
            'PGHOST' => $host,
            'PGPORT' => (string) $port,
            'PGUSER' => $username,
            'PGPASSWORD' => $password,
            'PGCONNECT_TIMEOUT' => (string) $this->connectTimeoutSeconds,
        ];
        foreach ([
            'sslmode' => 'PGSSLMODE',
            'sslcert' => 'PGSSLCERT',
            'sslkey' => 'PGSSLKEY',
            'sslrootcert' => 'PGSSLROOTCERT',
            'sslcrl' => 'PGSSLCRL',
            'sslpassword' => 'PGSSLPASSWORD',
            'channel_binding' => 'PGCHANNELBINDING',
        ] as $option => $variable) {
            if (isset($route[$option])) {
                if (! is_string($route[$option]) || $route[$option] === '' || preg_match('/[\x00-\x1f\x7f]/', $route[$option]) === 1) {
                    throw new RuntimeException('Archive TLS configuration is invalid.');
                }
                $environment[$variable] = $route[$option];
            }
        }
        $path = getenv('PATH');
        if (is_string($path) && $path !== '' && ! str_contains($path, "\0")) {
            $environment['PATH'] = $path;
        }

        return $environment;
    }

    private function executable(): string
    {
        if ($this->pgDump === ''
            || preg_match('/[\x00-\x1f\x7f]/', $this->pgDump) === 1
            || ! str_starts_with($this->pgDump, '/')
            || in_array('..', explode('/', $this->pgDump), true)) {
            throw new RuntimeException('pg_dump must be an absolute path.');
        }

        return $this->pgDump;
    }
}
