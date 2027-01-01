<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Internal;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Kernel\Runtime\RuntimeTopology;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class RuntimeSection implements ConfigSection
{
    public function key(): string
    {
        return 'runtime';
    }

    public function settingsClass(): string
    {
        return RuntimeOptions::class;
    }

    public function compile(ConfigReader $config): RuntimeOptions
    {
        $topology = RuntimeTopology::from($config->oneOf('topology', RuntimeTopology::Classic->value, array_column(RuntimeTopology::cases(), 'value')));
        $maxRequests = $config->int('pm_max_requests', $topology->defaultPmMaxRequests(), 1, PHP_INT_MAX);
        if ($topology === RuntimeTopology::Distributed && $maxRequests !== 1) {
            $config->fail('pm_max_requests', 'distributed workers must exit after one request');
        }

        if ($config->bool('octane_allowed', $topology->allowsOctane()) !== $topology->allowsOctane()) {
            $config->fail('octane_allowed', 'must match the deployment topology');
        }

        $cells = $config->stringList('cells', []);
        if (! $config->has('cells')) {
            $cells = null;
        }
        $controlPlane = $config->nullableString('control_plane_cell');
        $roleMap = $config->stringMap('role_to_cell_map', []);
        if (! $config->has('role_to_cell_map')) {
            $roleMap = null;
        }
        if ($cells !== null) {
            if ($cells === [] || count($cells) !== count(array_unique($cells))) {
                $config->fail('cells', 'must declare a non-empty list of distinct cells');
            }
            if ($controlPlane !== null && ! in_array($controlPlane, $cells, true)) {
                $config->fail('control_plane_cell', 'must name a declared cell');
            }
            if ($roleMap !== null && array_diff($roleMap, $cells) !== []) {
                $config->fail('role_to_cell_map', 'all database roles must target declared cells');
            }
        }

        // The runtime package owns telemetry fields in applications that install it.
        $config->subtree('otel_pii');

        return new RuntimeOptions(
            topology: $topology,
            problemTypePrefix: $config->string('problem_type_prefix', 'urn:app:error:'),
            serviceId: $config->nullableString('service_id'),
            secretsDir: $config->nullableString('secrets_dir'),
            fpmRequestTmpDir: $config->nullableString('fpm_request_tmp_dir'),
            readinessConnection: $config->nullableString('readiness_connection'),
            readinessSchema: $config->string('readiness_schema', 'integration'),
            pinnedConfigFalse: $config->stringList('pinned_config_false', []),
            apcuAllowedPrefixes: $config->stringList('apcu_allowed_prefixes', []),
            queueNames: $config->stringList('queue_names', []),
            cells: $cells,
            controlPlaneCell: $controlPlane,
            roleToCellMap: $roleMap,
            pmMaxRequests: $maxRequests,
            strictBackendAffinity: $config->bool('strict_backend_affinity', $topology->defaultStrictBackendAffinity()),
            schedulerLockStore: $config->string('scheduler_lock_store', $topology->defaultSchedulerLockStore()),
        );
    }
}
