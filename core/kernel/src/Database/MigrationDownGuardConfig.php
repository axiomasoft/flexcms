<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use InvalidArgumentException;

/**
 * Parameterized configuration for the 4-factor MigrationDownGuard, keeping product names and
 * host environment variable prefixes strictly externalized to host configuration.
 */
final readonly class MigrationDownGuardConfig
{
    private const string PREFIX_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/D';

    /**
     * @param  list<string>  $defaultAllowedHosts
     * @param  list<string>  $extraDbNamePatterns
     */
    public function __construct(
        public string $prefix = 'app',
        public string $runIdEnvVar = 'TEST_RUN_ID',
        public string $allowedHostsEnvVar = 'TEST_ALLOWED_DB_HOSTS',
        public string $confirmDbEnvVar = 'CONFIRM_DESTRUCTIVE_DB',
        public array $defaultAllowedHosts = ['127.0.0.1', 'localhost', 'postgres'],
        public array $extraDbNamePatterns = [],
    ) {
        if (preg_match(self::PREFIX_PATTERN, $this->prefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid MigrationDownGuard prefix "%s".', $this->prefix));
        }

        if ($this->runIdEnvVar === '' || $this->allowedHostsEnvVar === '' || $this->confirmDbEnvVar === '') {
            throw new InvalidArgumentException('MigrationDownGuard environment variable names must be non-empty.');
        }
    }
}
