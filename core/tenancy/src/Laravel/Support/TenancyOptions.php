<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel\Support;

use Flex\Tenancy\Impersonation\Enums\ImpersonationProfile;
use Flex\Tenancy\Integration\Enums\WakeupDriver;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Data\SecretRef;
use Packman\Config\Laravel\ConfigurationValidator;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class TenancyOptions
{
    /**
     * @param  list<string>  $oidcAllowedAlgs
     */
    public function __construct(
        public string $centralConnection,
        public string $storageDurableDriver,
        public string $storageDurableRoot,
        public string $storageEphemeralRoot,
        public bool $hostIdentificationEnabled,
        public bool $hostCache,
        public int $hostCacheTtl,
        public ?string $hostCacheStore,
        public bool $domainTrustEnabled,
        public int $domainTrustChallengeTtlSeconds,
        public StatusGatePolicy $statusGate,
        public bool $oidcEnabled,
        public ?string $oidcIssuer,
        public ?string $oidcClientId,
        public ?SecretRef $oidcClientSecret,
        public ?string $oidcRedirectUri,
        public array $oidcAllowedAlgs,
        public int $oidcLeewaySeconds,
        public string $oidcGuard,
        public ?string $oidcDiscoveryCacheStore,
        public int $oidcDiscoveryCacheTtl,
        public ?string $oidcJwksCacheStore,
        public int $oidcJwksCacheTtl,
        public int $oidcJwksRefetchCooldownSeconds,
        public ImpersonationPolicy $impersonation,
        public int $oidcMaxSessionLifetimeMinutes,
        public ?string $workspacePathSegment,
        public AccountLifecyclePolicy $lifecycle,
        public WakeupDriver $wakeupDriver,
        public string $wakeupRootConnection,
        public int $wakeupLeaseSeconds,
        public string $membershipGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(#[\SensitiveParameter] array $config): self
    {
        $violations = new ConfigurationValidator;
        $violations->rejectUnknownKeys($config, [
            'central_connection', 'storage', 'host_identification', 'domain_trust', 'status_gate', 'oidc',
            'workspace', 'trial_days', 'grace_days', 'platform_domain', 'impersonation', 'wakeup', 'membership_guard',
        ], 'flex-tenancy');

        $centralConnection = self::nonEmpty(violations: $violations, path: 'central_connection', value: $config['central_connection'] ?? 'pgsql');

        $storage = self::section($violations, 'storage', $config['storage'] ?? [], ['durable_driver', 'durable_root', 'ephemeral_root']);
        $storageDurableDriver = self::nonEmpty(
            violations: $violations,
            path: 'storage.durable_driver',
            value: $storage['durable_driver'] ?? 'local',
        );
        $storageDurableRoot = self::nonEmpty(
            violations: $violations,
            path: 'storage.durable_root',
            value: $storage['durable_root'] ?? 'storage/app/flex/tenancy-durable',
        );
        $storageEphemeralRoot = self::nonEmpty(
            violations: $violations,
            path: 'storage.ephemeral_root',
            value: $storage['ephemeral_root'] ?? 'storage/app/flex/tenancy-ephemeral',
        );

        $hostIdentification = self::section($violations, 'host_identification', $config['host_identification'] ?? [], ['enabled', 'cache', 'cache_ttl', 'cache_store']);
        $hostIdentificationEnabled = self::bool(
            violations: $violations,
            path: 'host_identification.enabled',
            value: $hostIdentification['enabled'] ?? false,
        );
        $hostCache = self::bool(
            violations: $violations,
            path: 'host_identification.cache',
            value: $hostIdentification['cache'] ?? true,
        );
        $hostCacheTtl = self::nonNegativeInt(
            violations: $violations,
            path: 'host_identification.cache_ttl',
            value: $hostIdentification['cache_ttl'] ?? 300,
        );
        $hostCacheStore = self::nullableNonEmptyString($violations, 'host_identification.cache_store', $hostIdentification['cache_store'] ?? null);

        $domainTrust = self::section($violations, 'domain_trust', $config['domain_trust'] ?? [], ['enabled', 'challenge_ttl_seconds']);
        $domainTrustEnabled = self::bool(violations: $violations, path: 'domain_trust.enabled', value: $domainTrust['enabled'] ?? false);
        $domainTrustChallengeTtlSeconds = self::positiveInt(
            violations: $violations,
            path: 'domain_trust.challenge_ttl_seconds',
            value: $domainTrust['challenge_ttl_seconds'] ?? 300,
        );

        $statusGate = self::statusGate(violations: $violations, config: $config);

        $oidc = self::section($violations, 'oidc', $config['oidc'] ?? [], [
            'enabled', 'issuer', 'client_id', 'client_secret', 'redirect_uri', 'allowed_algs', 'leeway_seconds',
            'guard', 'discovery', 'jwks', 'impersonation', 'max_session_lifetime_minutes',
        ]);
        $oidcEnabled = self::bool(violations: $violations, path: 'oidc.enabled', value: $oidc['enabled'] ?? false);
        $oidcIssuer = self::nullableNonEmptyString($violations, 'oidc.issuer', $oidc['issuer'] ?? null);
        $oidcClientId = self::nullableNonEmptyString($violations, 'oidc.client_id', $oidc['client_id'] ?? null);
        $oidcClientSecret = self::optionalSecret(violations: $violations, path: 'oidc.client_secret', value: $oidc['client_secret'] ?? null);
        $oidcRedirectUri = self::nullableNonEmptyString($violations, 'oidc.redirect_uri', $oidc['redirect_uri'] ?? null);
        $oidcAllowedAlgs = self::stringList($violations, 'oidc.allowed_algs', $oidc['allowed_algs'] ?? ['RS256']);
        $oidcLeewaySeconds = self::nonNegativeInt(violations: $violations, path: 'oidc.leeway_seconds', value: $oidc['leeway_seconds'] ?? 30);
        $oidcGuard = self::nonEmpty(violations: $violations, path: 'oidc.guard', value: $oidc['guard'] ?? 'web');

        $discovery = self::section($violations, 'oidc.discovery', $oidc['discovery'] ?? [], ['cache_store', 'cache_ttl']);
        $oidcDiscoveryCacheStore = self::nullableNonEmptyString($violations, 'oidc.discovery.cache_store', $discovery['cache_store'] ?? null);
        $oidcDiscoveryCacheTtl = self::positiveInt(
            violations: $violations,
            path: 'oidc.discovery.cache_ttl',
            value: $discovery['cache_ttl'] ?? 3600,
        );

        $jwks = self::section($violations, 'oidc.jwks', $oidc['jwks'] ?? [], ['cache_store', 'cache_ttl', 'refetch_cooldown_seconds']);
        $oidcJwksCacheStore = self::nullableNonEmptyString($violations, 'oidc.jwks.cache_store', $jwks['cache_store'] ?? null);
        $oidcJwksCacheTtl = self::positiveInt(violations: $violations, path: 'oidc.jwks.cache_ttl', value: $jwks['cache_ttl'] ?? 3600);
        $oidcJwksRefetchCooldownSeconds = self::positiveInt(
            violations: $violations,
            path: 'oidc.jwks.refetch_cooldown_seconds',
            value: $jwks['refetch_cooldown_seconds'] ?? 60,
        );

        $impersonationConfig = self::section($violations, 'oidc.impersonation', $oidc['impersonation'] ?? [], ['enabled']);
        $profileConfig = self::section($violations, 'impersonation', $config['impersonation'] ?? [], ['profile']);
        $configuredProfile = $profileConfig['profile'] ?? 'standard';
        $profile = is_string($configuredProfile) ? ImpersonationProfile::tryFrom($configuredProfile) : null;

        if ($profile === null) {
            $violations->add(path: 'flex-tenancy.impersonation.profile', message: 'must be dev, standard, or regulated');
            $profile = ImpersonationProfile::Standard;
        }

        $impersonation = new ImpersonationPolicy(
            enabled: self::bool(violations: $violations, path: 'oidc.impersonation.enabled', value: $impersonationConfig['enabled'] ?? false),
            profile: $profile,
        );

        $oidcMaxSessionLifetimeMinutes = self::positiveInt(
            violations: $violations,
            path: 'oidc.max_session_lifetime_minutes',
            value: $oidc['max_session_lifetime_minutes'] ?? 720,
        );

        if ($oidcEnabled) {
            if ($oidcIssuer === null) {
                $violations->add(path: 'oidc.issuer', message: 'must be non-empty when oidc.enabled is true');
            }

            if ($oidcClientId === null) {
                $violations->add(path: 'oidc.client_id', message: 'must be non-empty when oidc.enabled is true');
            }

            if ($oidcRedirectUri === null) {
                $violations->add(path: 'oidc.redirect_uri', message: 'must be non-empty when oidc.enabled is true');
            }

            if ($oidcClientSecret === null || ! $oidcClientSecret->isPresent()) {
                $violations->add(path: 'oidc.client_secret', message: 'must be present when oidc.enabled is true');
            }

            if ($oidcAllowedAlgs === []) {
                $violations->add(path: 'oidc.allowed_algs', message: 'must not be empty when oidc.enabled is true');
            }
        }

        $workspace = self::section($violations, 'workspace', $config['workspace'] ?? [], ['path_segment']);
        $workspacePathSegment = self::nullableNonEmptyString($violations, 'workspace.path_segment', $workspace['path_segment'] ?? 'w');

        $lifecycle = new AccountLifecyclePolicy(
            trialDays: self::nonNegativeInt(violations: $violations, path: 'trial_days', value: $config['trial_days'] ?? 14),
            graceDays: self::nonNegativeInt(violations: $violations, path: 'grace_days', value: $config['grace_days'] ?? 30),
            platformDomain: self::nonEmpty(violations: $violations, path: 'platform_domain', value: $config['platform_domain'] ?? 'example.test'),
        );

        $wakeup = self::section($violations, 'wakeup', $config['wakeup'] ?? [], ['driver', 'root_connection', 'lease_seconds']);
        $driver = $wakeup['driver'] ?? WakeupDriver::LocalSweep->value;
        $wakeupDriver = is_string($driver) ? WakeupDriver::tryFrom($driver) : null;

        if ($wakeupDriver === null) {
            $violations->add(path: 'wakeup.driver', message: 'must be local_sweep or root_registry');
            $wakeupDriver = WakeupDriver::LocalSweep;
        }

        $wakeupRootConnection = self::nullableNonEmptyString($violations, 'wakeup.root_connection', $wakeup['root_connection'] ?? null) ?? '';

        if ($wakeupDriver === WakeupDriver::RootRegistry && $wakeupRootConnection === '') {
            $violations->add(path: 'wakeup.root_connection', message: 'must be non-empty when wakeup.driver is root_registry');
        }

        $wakeupLeaseSeconds = self::positiveInt(violations: $violations, path: 'wakeup.lease_seconds', value: $wakeup['lease_seconds'] ?? 60);

        $membershipGuardConfig = self::section($violations, 'membership_guard', $config['membership_guard'] ?? [], ['guard']);
        $membershipGuard = self::nonEmpty(
            violations: $violations,
            path: 'membership_guard.guard',
            value: $membershipGuardConfig['guard'] ?? 'web',
        );

        $violations->failIfAny();

        return new self(
            centralConnection: $centralConnection,
            storageDurableDriver: $storageDurableDriver,
            storageDurableRoot: $storageDurableRoot,
            storageEphemeralRoot: $storageEphemeralRoot,
            hostIdentificationEnabled: $hostIdentificationEnabled,
            hostCache: $hostCache,
            hostCacheTtl: $hostCacheTtl,
            hostCacheStore: $hostCacheStore,
            domainTrustEnabled: $domainTrustEnabled,
            domainTrustChallengeTtlSeconds: $domainTrustChallengeTtlSeconds,
            statusGate: $statusGate,
            oidcEnabled: $oidcEnabled,
            oidcIssuer: $oidcIssuer,
            oidcClientId: $oidcClientId,
            oidcClientSecret: $oidcClientSecret,
            oidcRedirectUri: $oidcRedirectUri,
            oidcAllowedAlgs: $oidcAllowedAlgs,
            oidcLeewaySeconds: $oidcLeewaySeconds,
            oidcGuard: $oidcGuard,
            oidcDiscoveryCacheStore: $oidcDiscoveryCacheStore,
            oidcDiscoveryCacheTtl: $oidcDiscoveryCacheTtl,
            oidcJwksCacheStore: $oidcJwksCacheStore,
            oidcJwksCacheTtl: $oidcJwksCacheTtl,
            oidcJwksRefetchCooldownSeconds: $oidcJwksRefetchCooldownSeconds,
            impersonation: $impersonation,
            oidcMaxSessionLifetimeMinutes: $oidcMaxSessionLifetimeMinutes,
            workspacePathSegment: $workspacePathSegment,
            lifecycle: $lifecycle,
            wakeupDriver: $wakeupDriver,
            wakeupRootConnection: $wakeupRootConnection,
            wakeupLeaseSeconds: $wakeupLeaseSeconds,
            membershipGuard: $membershipGuard,
        );
    }

    /**
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    private static function section(ConfigurationValidator $violations, string $path, mixed $value, array $keys): array
    {
        if (! is_array($value)) {
            $violations->add('flex-tenancy.'.$path, 'must be a configuration map');

            return [];
        }

        $violations->rejectUnknownKeys($value, $keys, 'flex-tenancy.'.$path);

        return $value;
    }

    /** @param array<string, mixed> $config */
    private static function statusGate(ConfigurationValidator $violations, array $config): StatusGatePolicy
    {
        $statusGate = self::section($violations, 'status_gate', $config['status_gate'] ?? [], ['payment_route', 'export_route', 'read_only_methods']);
        $paymentRoute = self::nullableNonEmptyString($violations, 'status_gate.payment_route', $statusGate['payment_route'] ?? null);
        $exportRoute = self::nullableNonEmptyString($violations, 'status_gate.export_route', $statusGate['export_route'] ?? null);
        $methods = self::stringList($violations, 'status_gate.read_only_methods', $statusGate['read_only_methods'] ?? ['GET', 'HEAD', 'OPTIONS']);
        $normalized = array_values(array_unique(array_map(
            strtoupper(...),
            $methods,
        )));

        if ($normalized === []) {
            $violations->add(path: 'status_gate.read_only_methods', message: 'must not be empty');
            $normalized = ['GET'];
        }

        return new StatusGatePolicy(
            paymentRoute: $paymentRoute,
            exportRoute: $exportRoute,
            readOnlyMethods: $normalized,
        );
    }

    private static function optionalSecret(ConfigurationValidator $violations, string $path, mixed $value): ?SecretRef
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            return new SecretRef($value);
        }

        $violations->add(path: $path, message: 'must be a string or null');

        return null;
    }

    /** @return list<string> */
    private static function stringList(ConfigurationValidator $violations, string $path, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $violations->add($path, 'must be a list of strings');

            return [];
        }

        $resolved = [];

        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $resolved[] = $item;
            } else {
                $violations->add($path, 'must contain only non-empty strings');
            }
        }

        return $resolved;
    }

    private static function bool(ConfigurationValidator $violations, string $path, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a boolean');

        return false;
    }

    private static function nonEmpty(ConfigurationValidator $violations, string $path, mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a non-empty string');

        return 'invalid';
    }

    private static function nullableNonEmptyString(ConfigurationValidator $violations, string $path, mixed $value): ?string
    {
        return $value === null || $value === '' ? null : self::nonEmpty($violations, $path, $value);
    }

    private static function nonNegativeInt(ConfigurationValidator $violations, string $path, mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a non-negative integer');

        return 0;
    }

    private static function positiveInt(ConfigurationValidator $violations, string $path, mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a positive integer');

        return 1;
    }
}
