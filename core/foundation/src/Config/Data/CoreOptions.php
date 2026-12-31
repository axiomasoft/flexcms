<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Data;

use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Audit\Contracts\AuditRetention;
use Flex\Foundation\Context\Contracts\ImpersonationService;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Departments\Contracts\DepartmentRepository;
use Flex\Foundation\Features\Contracts\FeatureFlags;
use Flex\Foundation\Messaging\Enums\PubSubDriver;
use Flex\Foundation\Settings\Contracts\SettingsRepository;
use Packman\Attributes\Api;
use Packman\Settings\Contracts\SettingDefaultsProviderInterface as SettingDefaultsProvider;

#[Api(since: '1.0')]
final readonly class CoreOptions
{
    /**
     * @param  class-string<TenantContextResolver>  $tenantContextResolver
     * @param  class-string<TenancyManager>  $tenancyManager
     * @param  class-string<ImpersonationService>  $impersonationService
     * @param  class-string<SettingsRepository>  $settingsRepository
     * @param  class-string<AuditLogger>  $auditLogger
     * @param  class-string<AuditRetention>  $auditRetention
     * @param  class-string<SettingDefaultsProvider>  $settingDefaultsProvider
     * @param  class-string<FeatureFlags>  $featureFlags
     * @param  class-string<DepartmentRepository>  $departmentRepository
     * @param  class-string<DataScopeAuthorizer>  $dataScopeAuthorizer
     * @param  list<string>  $acknowledgedDangerousModes  exact config paths of dangerous modes accepted in production
     */
    public function __construct(
        public string $tenantContextResolver,
        public string $tenancyManager,
        public string $impersonationService,
        public string $settingsRepository,
        public string $auditLogger,
        public string $auditRetention,
        public string $settingDefaultsProvider,
        public string $featureFlags,
        public string $departmentRepository,
        public string $dataScopeAuthorizer,
        public string $storageDurableRoot,
        public string $storageEphemeralRoot,
        public ?string $viewsConnection,
        public bool $auditEnabled,
        public string $settingsCacheStore,
        public ?int $settingsCacheTtl,
        public string $settingsCachePrefix,
        public PubSubDriver $pubsubDriver,
        public int $pubsubPollIntervalMicroseconds,
        public bool $pubsubOctaneWorkerOptIn,
        public string $pubsubRetention,
        public int $messagingLeaseSeconds,
        public int $messagingBatchSize,
        public int $messagingMaxAttempts,
        public int $messagingBackoffCapSeconds,
        public string $messagingOutboxRetention,
        public string $messagingDeadRetention,
        public ?string $messagingInboxRetention,
        public array $acknowledgedDangerousModes = [],
    ) {}
}
