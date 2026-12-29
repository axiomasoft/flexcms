<?php

declare(strict_types=1);

namespace Packman\Doctor;

use LogicException;
use Packman\Attributes\Api;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Contracts\HealthCheck;

/**
 * Pure-PHP in-memory implementation of {@see DoctorRegistryContract} requiring no Laravel container.
 */
#[Api(since: '1.1')]
final readonly class InMemoryDoctorRegistry implements DoctorRegistryContract
{
    /** @var list<DoctorCheck> */
    private array $checks;

    /** @var list<HealthCheck> */
    private array $healthChecks;

    /**
     * @param  iterable<DoctorCheck>  $checks
     * @param  iterable<HealthCheck>  $healthChecks
     */
    public function __construct(iterable $checks = [], iterable $healthChecks = [])
    {
        $indexedChecks = [];

        foreach ($checks as $check) {
            if (isset($indexedChecks[$check->key()])) {
                throw new LogicException(sprintf('Doctor check key "%s" is registered twice.', $check->key()));
            }

            $indexedChecks[$check->key()] = $check;
        }

        ksort($indexedChecks, SORT_STRING);
        $this->checks = array_values($indexedChecks);

        $indexedHealth = [];

        foreach ($healthChecks as $healthCheck) {
            $code = $healthCheck->code();

            if (isset($indexedHealth[$code])) {
                throw new LogicException('HEALTH_CHECK_KEY_DUPLICATE: '.$code);
            }

            $indexedHealth[$code] = $healthCheck;
        }

        ksort($indexedHealth, SORT_STRING);
        $this->healthChecks = array_values($indexedHealth);
    }

    /** @return list<DoctorCheck> */
    public function all(): array
    {
        return $this->checks;
    }

    /**
     * @param  list<string>  $prefixes  empty selects every check
     * @return list<DoctorCheck>
     */
    public function matching(array $prefixes): array
    {
        if ($prefixes === []) {
            return $this->checks;
        }

        return array_values(array_filter(
            $this->checks,
            static fn (DoctorCheck $check): bool => array_any(
                $prefixes,
                static fn (string $prefix): bool => self::matches($check->key(), $prefix),
            ),
        ));
    }

    /**
     * @param  list<string>  $prefixes
     * @return list<string>
     */
    public function unmatched(array $prefixes): array
    {
        $keys = array_map(static fn (DoctorCheck $check): string => $check->key(), $this->checks);

        return array_values(array_filter(
            $prefixes,
            static fn (string $prefix): bool => array_all(
                $keys,
                static fn (string $key): bool => ! self::matches($key, $prefix),
            ),
        ));
    }

    /** @return list<HealthCheck> */
    public function healthChecks(): array
    {
        return $this->healthChecks;
    }

    /** A prefix selects whole key segments: `core.schema` selects `core.schema.tables`, not `core.schemaX`. */
    private static function matches(string $key, string $prefix): bool
    {
        return $key === $prefix || str_starts_with($key, $prefix.'.');
    }
}
