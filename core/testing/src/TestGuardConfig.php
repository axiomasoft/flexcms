<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use InvalidArgumentException;

final readonly class TestGuardConfig
{
    /** @param array{cp: string, template: string, account: string} $dbNamePatterns Each regex captures a named run group. */
    public function __construct(
        public string $prefix,
        public string $runIdEnvVar,
        public string $allowedDbHostsEnvVar,
        public array $dbNamePatterns,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,23}\z/', $prefix) !== 1) {
            throw new InvalidArgumentException('Invalid test resource prefix.');
        }
        foreach ([$runIdEnvVar, $allowedDbHostsEnvVar] as $env) {
            if (preg_match('/\A[A-Z][A-Z0-9_]*\z/', $env) !== 1) {
                throw new InvalidArgumentException('Invalid test guard environment variable.');
            }
        }
    }

    public static function forPrefix(string $prefix): self
    {
        $variable = strtoupper($prefix).'_TEST_';
        $name = preg_quote($prefix, '/');

        return new self($prefix, $variable.'RUN_ID', $variable.'ALLOWED_DB_HOSTS', [
            'cp' => '/\A'.$name.'_test_(?<run>[0-9a-f]{8})_cp\z/',
            'template' => '/\A'.$name.'_test_(?<run>[0-9a-f]{8})_tpl_v[0-9]+\z/',
            'account' => '/\Aacc_[0-9a-f]{16}_sim_(?<run>[0-9a-f]{8})\z/',
        ]);
    }

    public function runId(?string $runId = null): string
    {
        if ($runId === null) {
            $value = getenv($this->runIdEnvVar);
            $runId = $value === false ? '' : $value;
        }
        if (preg_match('/\A[0-9a-f]{8}\z/', $runId) !== 1) {
            throw new UnsafeDatabaseTargetException('Expected an explicit eight-hex test run ID.');
        }

        return $runId;
    }

    public function kind(string $database, string $runId): string
    {
        foreach ($this->dbNamePatterns as $kind => $pattern) {
            if (preg_match($pattern, $database, $match) === 1 && $match[0] === $database && ($match['run'] ?? null) === $runId) {
                return $kind;
            }
        }

        throw new UnsafeDatabaseTargetException('Database name does not belong to the test run.');
    }

    public function assertEnvironmentAndHost(string $host): void
    {
        if (getenv('APP_ENV') !== 'testing'
            || (array_key_exists('APP_ENV', $_ENV) && $_ENV['APP_ENV'] !== 'testing')) {
            throw new UnsafeDatabaseTargetException('Destructive test operations require APP_ENV=testing.');
        }
        $allowed = getenv($this->allowedDbHostsEnvVar);
        if ($allowed === false || ! self::validHost($host)
            || ! in_array($host, array_map(trim(...), explode(',', $allowed)), true)) {
            throw new UnsafeDatabaseTargetException('Database host is outside the test allowlist.');
        }
    }

    public static function validHost(string $host): bool
    {
        return preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9.-]*\z/', $host) === 1
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function ownershipTag(string $runId, string $kind, int $pid): string
    {
        return $this->prefix.'-test-run:'.$runId.':kind='.$kind.':pid='.$pid;
    }
}
