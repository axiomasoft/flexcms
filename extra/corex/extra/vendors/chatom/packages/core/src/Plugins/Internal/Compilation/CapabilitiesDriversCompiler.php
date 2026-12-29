<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class CapabilitiesDriversCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{capabilities: list<CapabilityDefinition>, drivers: array<string, array<string, class-string>>, driverDefaults: array<string, string>}
     */
    public function compile(array $enabled): array
    {
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['capabilities'] ?? [] as $capability) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $capability->id) !== 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} capability";

                    continue;
                }

                if ($capability->evaluator !== null) {
                    $this->checks->checkClass($id, $node, 'capability', $capability->evaluator, CapabilityEvaluator::class);
                }
            }

            $seenDrivers = [];
            foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory]) {
                if (DriverKind::tryFrom($type) === null || preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} driver {$type}:{$name}";

                    continue;
                }

                if (isset($seenDrivers["{$type}:{$name}"])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION driver {$type}:{$name} ({$id}, {$id})";

                    continue;
                }
                $seenDrivers["{$type}:{$name}"] = true;
                $this->checks->checkClass($id, $node, 'driver', $factory, DriverFactory::class);
            }
        }

        $capabilities = [];
        $drivers = [];
        $driverDefaults = [];

        foreach ([Capability::Reactions, Capability::Pins, Capability::ExtensionChildStorage] as $capability) {
            $this->checks->reserve('capability', $capability->value);
        }
        foreach (ConfigurationCompiler::DRIVER_FALLBACKS as $type => $builtin) {
            $this->checks->reserve('driver', "{$type}:{$builtin}");
        }

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['capabilities'] ?? [] as $capability) {
                if ($this->checks->claim('capability', $capability->id, $id)) {
                    $capabilities[] = $capability;
                }
            }

            foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory, $default]) {
                if ($this->checks->claim('driver', "{$type}:{$name}", $id) && class_exists($factory)) {
                    $drivers[$type][$name] = $factory;
                }

                if ($default === true && $this->checks->claim('driver-default', $type, $id)) {
                    $driverDefaults[$type] = $name;
                }
            }
        }

        ksort($drivers, SORT_STRING);
        foreach ($drivers as &$byName) {
            ksort($byName, SORT_STRING);
        }
        ksort($driverDefaults, SORT_STRING);

        return [
            'capabilities' => $capabilities,
            'drivers' => $drivers,
            'driverDefaults' => $driverDefaults,
        ];
    }
}
