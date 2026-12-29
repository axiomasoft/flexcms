<?php

declare(strict_types=1);

namespace Tenant\Laravel\Diagnostics;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Configuration\TenantOptionsLoader;
use Tenant\Laravel\Internal\Facilities\FacilityConfigDiagnostics;
use Tenant\Laravel\Internal\Queue\QueueConfiguration;
use Tenant\Laravel\Laravel\StorageDriverRegistry;

/**
 * Read-only diagnostic check for Tenant extensions, central connection, queue commit mode, and facilities.
 */
#[Api(since: '1.0')]
final readonly class TenantDoctorCheck implements DoctorCheck
{
    /** @param (Closure(): TenantOptions)|null $optionsResolver */
    public function __construct(
        private Repository $config,
        private ?TenantOptions $options = null,
        private ?Closure $optionsResolver = null,
        private bool $queueManaged = true,
        private ?StorageDriverRegistry $storageDrivers = null,
    ) {}

    #[Override]
    public function key(): string
    {
        return 'tenant.runtime.configuration';
    }

    #[Override]
    public function title(): string
    {
        return 'Tenant runtime and facility configuration';
    }

    /** @return list<DoctorFinding> */
    #[Override]
    public function run(DoctorContext $context): array
    {
        $findings = [];

        if (! extension_loaded('intl')) {
            $findings[] = DoctorFinding::error(
                code: 'tenant.doctor.ext_intl_missing',
                message: 'PHP extension ext-intl is required for NFC identity validation.',
                remediation: 'Install and enable the PHP intl extension.',
            );
        }

        if (! extension_loaded('posix')) {
            $findings[] = DoctorFinding::error(
                code: 'tenant.doctor.ext_posix_missing',
                message: 'PHP extension ext-posix is required for fail-stop FPM boundary guards.',
                remediation: 'Install and enable the PHP posix extension.',
            );
        }

        [$options, $optionsFinding] = $this->resolveOptions();

        if ($optionsFinding !== null) {
            return [...$findings, $optionsFinding];
        }

        assert($options instanceof TenantOptions);

        $findings = [
            ...$findings,
            ...new FacilityConfigDiagnostics(
                $this->config,
                $options,
                allowRewrittenDrivers: true,
                queueManaged: $this->queueManaged,
                supportedStorageDrivers: $this->storageDrivers?->drivers() ?? ['local'],
            )->findings(),
        ];

        if ($this->queueManaged || $options->runtimeProfile === RuntimeProfile::PgDatabase) {
            foreach (QueueConfiguration::mismatches($this->config, $options->centralConnection, databaseCommitOnly: ! $this->queueManaged) as $key => $expected) {
                $value = var_export($expected, true);
                $findings[] = DoctorFinding::error(
                    code: str_ends_with($key, '.after_commit') ? 'tenant.doctor.queue_after_commit' : 'tenant.doctor.queue_route',
                    message: sprintf('Queue configuration key %s must be %s.', $key, $value),
                    remediation: sprintf('Set %s to %s in config/queue.php.', $key, $value),
                    evidence: ['key' => $key, 'expected' => $expected],
                );
            }
        }

        if ($findings === []) {
            return [
                DoctorFinding::ok(
                    code: 'tenant.doctor.healthy',
                    message: 'Tenant PHP extensions, central connection, queue commit policy, and facilities are valid.',
                    evidence: ['runtime_profile' => $options->runtimeProfile->value, 'central_connection' => $options->centralConnection, 'cache_stores' => count($options->cacheStores)],
                ),
            ];
        }

        return $findings;
    }

    /** @return array{0: ?TenantOptions, 1: ?DoctorFinding} */
    private function resolveOptions(): array
    {
        if ($this->options instanceof TenantOptions) {
            return [$this->options, null];
        }

        try {
            $options = $this->optionsResolver instanceof Closure
                ? ($this->optionsResolver)()
                : TenantOptionsLoader::load($this->config);

            return [$options, null];
        } catch (TenantFailure $exception) {
            $cause = $exception->causes()[0] ?? $exception;

            return [
                null,
                DoctorFinding::error(
                    code: 'tenant.doctor.invalid_options',
                    message: $cause->getMessage() !== '' ? $cause->getMessage() : 'Configuration key "tenant" is invalid.',
                    remediation: 'Fix the invalid tenant configuration keys reported above.',
                ),
            ];
        } catch (InvalidConfiguration $exception) {
            return [
                null,
                DoctorFinding::error(
                    code: 'tenant.doctor.invalid_options',
                    message: $exception->getMessage(),
                    remediation: 'Fix the invalid tenant configuration keys reported above.',
                ),
            ];
        }
    }
}
