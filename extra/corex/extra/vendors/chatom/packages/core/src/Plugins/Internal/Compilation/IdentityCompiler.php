<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\PluginManifest;
use Chatom\Telemetry\Enums\ProjectionCode;
use Packman\Attributes\Internal;
use ReflectionClass;

/** Lowers explicit identities to the existing family compiler inputs without resolving handlers. */
/** @phpstan-import-type Declarations from \Chatom\Plugins\PluginRegistrar
 * @phpstan-import-type NormalizedDeclarations from \Chatom\Plugins\PluginRegistrar
 * @phpstan-import-type IdentityClaims from \Chatom\Plugins\Internal\CompiledPluginGraph
 */
#[Internal]
final readonly class IdentityCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: class-string, manifest: PluginManifest, declarations: array<string, list<mixed>>}>  $enabled
     *
     * @param-out array<string, array{class: class-string, manifest: PluginManifest, declarations: NormalizedDeclarations}> $enabled
     *
     * @param  array<string, Declarations>  $registrations
     *
     * @param-out array<string, Declarations> $registrations
     *
     * @return IdentityClaims
     */
    public function compile(array &$enabled, array &$registrations = []): array
    {
        foreach (ContributionCatalogue::CORE_HEALTH as $key) {
            $this->checks->reserve('health slice', $key);
        }
        foreach (ProjectionCode::cases() as $projection) {
            $this->checks->reserve('projection', $projection->value);
        }
        foreach (['core', 'audit', 'registry'] as $key) {
            $this->checks->reserve('schema id', $key);
        }
        foreach (['chatom', 'chatom.actors', 'chatom.messages', 'chatom.route', 'chatom.operations', 'chatom.plugins', 'chatom.drivers', 'chatom.http', 'chatom.storage', 'chatom.wire', 'chatom.push', 'chatom.tenancy', 'chatom.migrations', 'chatom.ids', 'chatom.pagination', 'chatom.presence', 'chatom.content_filters', 'chatom.extra_data', 'chatom.unsafe', 'chatom.audit', 'chatom.broadcasting', 'chatom.search_projection'] as $key) {
            $this->checks->reserve('config section', $key);
        }
        $this->checks->reserve('outbox consumer', 'core.integration');
        foreach (ContributionCatalogue::coreCommands() as $name) {
            $this->checks->reserve('command name', $name);
        }
        foreach (PluginContributions::RESERVED_MESSAGE_FIELDS as $field) {
            $this->checks->reserve('message contributor key', $field);
        }
        foreach (PluginContributions::RESERVED_MESSAGE_OUTPUT_FIELDS as $field) {
            $this->checks->reserve('message output field', $field);
        }

        /** @var IdentityClaims $identities */
        $identities = [];
        foreach ($enabled as $owner => &$node) {
            foreach ($node['declarations'] as $slot => &$declarations) {
                if (! isset(ContributionCatalogue::SLOTS[$slot])) {
                    $this->checks->problems[] = "PLUGIN_UNKNOWN_REQUIRED_SLOT {$owner} {$slot}";

                    continue;
                }
                usort($declarations, static fn (mixed $a, mixed $b): int => strcmp(self::sortKey($a), self::sortKey($b)));
            }
            unset($declarations);
            ksort($node['declarations'], SORT_STRING);
            /** @var Declarations $declarative */
            $declarative = $node['declarations'];
            $registrations[$owner] = $declarative;
            foreach (ContributionCatalogue::DEFINITIONS as $slot => [$type, $property, $kind]) {
                $values = [];
                foreach ($node['declarations'][$slot] ?? [] as $index => $definition) {
                    $location = $node['class'].'::'.$slot.'['.$index.']';

                    if (! $definition instanceof $type) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$owner} {$location} expected {$type}";

                        continue;
                    }
                    $data = get_object_vars($definition);
                    $key = $data[$property] ?? null;

                    if (! is_string($key) || $key === '') {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$owner} {$location} missing identity";

                        continue;
                    }
                    $handler = $definition->handler;
                    $location .= ' '.$handler;
                    $claimed = $this->checks->claim($kind, $key, $owner, $location);
                    $this->checks->claim($slot.' handler', $handler, $owner, $location);

                    if (! class_exists($handler) || ! new ReflectionClass($handler)->isInstantiable()) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$owner} {$location} handler must be concrete";
                    }
                    $fields = $definition instanceof MessageContributorDefinition ? $this->fields($definition->fields, $owner, $location) : [];
                    foreach ($fields as $field) {
                        $this->checks->claim('message output field', $field, $owner, $location);
                    }

                    if ($claimed) {
                        $identities[$slot][$key] = ['owner' => $owner, 'handler' => $handler, 'fields' => $fields];

                        if ($definition instanceof ConfigSectionDefinition) {
                            $identities[$slot][$key]['readKey'] = $definition->readKey ?? $key;
                        }

                        if ($definition instanceof SpaceDefinition) {
                            $identities[$slot][$key]['settingsClass'] = $definition->settingsClass;
                            $identities[$slot][$key]['settingsProperty'] = $definition->settingsProperty;
                        }
                        $values[$key] = $handler;
                    }
                }
                ksort($values, SORT_STRING);

                if (isset($node['declarations'][$slot])) {
                    $node['declarations'][$slot] = array_values($values);
                }
            }
        }
        unset($node);
        ksort($identities, SORT_STRING);
        foreach ($identities as &$claims) {
            ksort($claims, SORT_STRING);
        }

        /** @var array<string, array{class: class-string, manifest: PluginManifest, declarations: NormalizedDeclarations}> $normalized */
        $normalized = $enabled;
        $enabled = $normalized;

        return $identities;
    }

    private static function sortKey(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return implode(':', array_map(static fn (mixed $part): string => is_scalar($part) ? (string) $part : serialize($part), $value));
        }
        $data = is_object($value) ? get_object_vars($value) : [];
        foreach (['id', 'key', 'code', 'name', 'projection', 'slug', 'actorType', 'family', 'destinationId'] as $field) {
            if (is_string($data[$field] ?? null)) {
                return $data[$field];
            }
        }

        return '';
    }

    /** @return list<string> */
    private function fields(mixed $fields, string $owner, string $location): array
    {
        if (! is_array($fields) || ! array_is_list($fields) || array_any($fields, static fn (mixed $field): bool => ! is_string($field) || $field === '')) {
            $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$owner} {$location} output fields must be nonempty strings";

            return [];
        }

        /** @var list<string> $fields */
        return $fields;
    }
}
