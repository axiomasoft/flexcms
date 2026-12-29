<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\CapabilityDiagnostic;
use Chatom\Diagnostics\Enums\Severity;
use Packman\Attributes\Internal;

/**
 * No-I/O configuration/readiness diagnostics from the compiled snapshot.
 */
#[Internal]
final class ConfigurationDiagnostics
{
    /**
     * @return list<CapabilityDiagnostic>
     */
    public static function collect(RuntimeDefinitions $definitions): array
    {
        $out = [];

        foreach ($definitions->unsafePaths as $path) {
            $out[] = new CapabilityDiagnostic(
                code: 'CFG-UNSAFE-001',
                severity: Severity::Warning,
                scope: "configuration:{$path}",
                message: "The unsafe setting [{$path}] is on, so its safety limit is off.",
                remediation: 'Disable this unsafe setting to restore safety limits. Production requires explicit acceptance with chatom.unsafe.allow_in_production / CHATOM_ALLOW_UNSAFE=true.',
            );
        }

        foreach ($definitions->capabilities->all() as $spaceId => $capabilities) {
            if ($definitions->plugins->messageFiles === null && $definitions->spaces->get($spaceId)->featureEnabled(Capability::Attachments->value)) {
                $out[] = new CapabilityDiagnostic(
                    code: 'CAP-FILES-002',
                    severity: Severity::Error,
                    scope: "space:{$spaceId}",
                    message: 'attachments are enabled but no message file provider is registered.',
                    remediation: 'Register a MessageFileSource via PluginRegistrar::messageFiles() (a plugin that provides message files) and bind the file model of the space, or disable the attachments feature for this space.',
                );
            }

            foreach ($capabilities->all() as $name => $state) {
                $plugin = $definitions->plugins->capability($name);

                if ($state === CapabilityState::Misconfigured) {
                    $out[] = new CapabilityDiagnostic(
                        code: self::code($name, $plugin),
                        severity: Severity::Error,
                        scope: "space:{$spaceId}",
                        message: "[{$name}] is turned on for space [{$spaceId}] but its setup is incomplete.",
                        remediation: self::remediation($name, $plugin),
                    );
                }

                if ($state === CapabilityState::Disabled && self::warnWhenDisabled($name, $plugin)) {
                    $out[] = new CapabilityDiagnostic(
                        code: self::disabledCode($name, $plugin),
                        severity: Severity::Info,
                        scope: "space:{$spaceId}",
                        message: "[{$name}] is turned off for space [{$spaceId}].",
                        remediation: 'Turn it on for the space and run chatom:schema:sync and migrate if the space needs it.',
                    );
                }
            }
        }

        return $out;
    }

    /**
     * @return list<array{code: string, severity: string, scope: string, message: string, remediation: string}>
     */
    public static function collectArrays(RuntimeDefinitions $definitions): array
    {
        return array_map(
            static fn (CapabilityDiagnostic $row): array => $row->toArray(),
            self::collect($definitions),
        );
    }

    /** A plugin capability reports under its own code; `…-001` (incomplete) pairs with `…-010` (disabled). */
    private static function code(string $capabilityName, ?CapabilityDefinition $plugin): string
    {
        return match ($capabilityName) {
            Capability::Reactions->value => 'CAP-REA-001',
            Capability::Pins->value => 'CAP-PIN-001',
            Capability::ExtensionChildStorage->value => 'CAP-EXT-001',
            default => $plugin->diagnosticCode ?? 'CAP-UNK-001',
        };
    }

    private static function disabledCode(string $capabilityName, ?CapabilityDefinition $plugin): string
    {
        return match ($capabilityName) {
            Capability::Reactions->value => 'CAP-REA-010',
            Capability::Pins->value => 'CAP-PIN-010',
            Capability::ExtensionChildStorage->value => 'CAP-EXT-010',
            default => $plugin?->diagnosticCode !== null ? (preg_replace('/-001$/', '-010', $plugin->diagnosticCode) ?? $plugin->diagnosticCode) : 'CAP-UNK-010',
        };
    }

    private static function remediation(string $capabilityName, ?CapabilityDefinition $plugin): string
    {
        return match ($capabilityName) {
            Capability::Reactions->value => 'Set chatom.models.reaction or disable reactions on the space.',
            Capability::Pins->value => 'Set chatom.models.pin or disable pins on the space.',
            Capability::ExtensionChildStorage->value => 'Register child-state nodes with an owner NodeStateStore.',
            default => $plugin->remediation ?? 'Complete the configuration the package of this feature documents, or turn the feature off for the space.',
        };
    }

    /** A plugin capability that declares a diagnostic code reports when a space disables it. */
    private static function warnWhenDisabled(string $capabilityName, ?CapabilityDefinition $plugin): bool
    {
        return $capabilityName === Capability::ExtensionChildStorage->value || $plugin?->diagnosticCode !== null;
    }
}
