<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Bootstrap;

use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Runtime\Fpm\FpmChildHygieneGuard;
use FlexCMS\Runtime\Observability\OtelPiiRedactor;
use FlexCMS\Runtime\ProgressHeartbeat;
use FlexCMS\Runtime\QueueRegistry;
use FlexCMS\Runtime\SqlGuardChain;
use FlexCMS\Runtime\TenantSqlGuard;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/** @internal Registers the shared process infrastructure of a runtime cell. */
final class RuntimePlatformBindings
{
    public static function register(Application $app): void
    {
        $enforcePinnedFlags = static function () use ($app): void {
            $config = $app->make('config');
            $config->set('cache.serializable_classes', false);
            $pinnedFalse = $config->get('runtime.pinned_config_false', []);
            if (is_array($pinnedFalse)) {
                foreach ($pinnedFalse as $key) {
                    if (is_string($key) && $key !== '') {
                        $config->set($key, false);
                    }
                }
            }
        };
        $enforcePinnedFlags();
        $app->booting($enforcePinnedFlags);

        $app->singleton(ConnectionHygiene::class);
        $app->singleton(StateMachineSqlGuard::class);
        $app->singleton(TenantSqlGuard::class);
        $app->singleton(SqlGuardChain::class);
        $app->singleton(ProgressHeartbeat::class, static fn (Application $app) => new ProgressHeartbeat($app->storagePath('runtime-progress')));
        $app->singleton(FileSecrets::class, static function (Application $app): FileSecrets {
            $config = $app->make('config');
            $dir = $config->get('runtime.secrets_dir');
            if (is_string($dir) && $dir !== '') {
                return new FileSecrets($dir);
            }
            $serviceId = $config->get('runtime.service_id');
            if (! is_string($serviceId) || $serviceId === '') {
                throw new RuntimeException('Missing runtime.service_id for FileSecrets mount.');
            }

            return new FileSecrets('/run/secrets/'.$serviceId);
        });
        $app->singleton(QueueRegistry::class, static fn (Application $app) => new QueueRegistry($app->make(FileSecrets::class), $app->make(ConnectionHygiene::class)));
        $app->singleton(FpmChildHygieneGuard::class, static function (Application $app): FpmChildHygieneGuard {
            $tmpDir = $app->bound(ConfigRepository::class)
                ? $app->make(ConfigRepository::class)->get('runtime.fpm_request_tmp_dir')
                : null;

            return new FpmChildHygieneGuard(is_string($tmpDir) && $tmpDir !== '' ? $tmpDir : null);
        });
        $app->singleton(OtelPiiRedactor::class, static function (Application $app): OtelPiiRedactor {
            if (! $app->bound(ConfigRepository::class)) {
                return new OtelPiiRedactor;
            }

            $config = $app->make(ConfigRepository::class);
            $rawExtraKeys = $config->get('runtime.otel_pii.extra_sensitive_key_patterns', []);
            $extraKeys = is_array($rawExtraKeys)
                ? array_values(array_filter($rawExtraKeys, static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : [];

            $rawExtraDetectors = $config->get('runtime.otel_pii.extra_value_detectors', []);
            /** @var array<string, string> $extraDetectors */
            $extraDetectors = [];
            if (is_array($rawExtraDetectors)) {
                foreach ($rawExtraDetectors as $kind => $pattern) {
                    if (is_string($kind) && $kind !== '' && is_string($pattern) && $pattern !== '') {
                        $extraDetectors[$kind] = $pattern;
                    }
                }
            }

            $rawPreserve = $config->get('runtime.otel_pii.preserve_keys');
            $preserveKeys = is_array($rawPreserve)
                ? array_values(array_filter($rawPreserve, static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : OtelPiiRedactor::DEFAULT_PRESERVE_KEYS;

            return new OtelPiiRedactor(
                extraSensitiveKeyPatterns: $extraKeys,
                extraValueDetectors: $extraDetectors,
                preserveKeys: $preserveKeys,
                redactTenDigitTaxId: (bool) $config->get('runtime.otel_pii.redact_ten_digit_tax_id', false),
            );
        });
    }
}
