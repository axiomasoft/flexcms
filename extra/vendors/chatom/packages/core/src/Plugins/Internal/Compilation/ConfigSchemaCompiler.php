<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Contracts\SchemaComponent;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class ConfigSchemaCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{sections: list<class-string<ConfigSection>>, schemaComponents: list<class-string<SchemaComponent>>, schemaOwners: array<class-string, string>}
     */
    public function compile(array $enabled): array
    {
        foreach (PluginGraphCompiler::CORE_SCHEMA_COMPONENTS as $class) {
            $this->checks->reserve('schema component', $class);
        }
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['config'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'config', $class, ConfigSection::class);
            }

            foreach ($declarations['schema'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'schema', $class, SchemaComponent::class);
            }
        }

        /** @var list<class-string> $sections */
        $sections = [];
        $schema = PluginGraphCompiler::CORE_SCHEMA_COMPONENTS;
        $schemaOwners = [];

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['config'] ?? [] as $value) {
                if (! $this->checks->claim('config section', $value, $id)) {
                    continue;
                }

                if (class_exists($value)) {
                    $sections[] = $value;
                }
            }

            foreach ($declarations['schema'] ?? [] as $component) {
                if ($this->checks->claim('schema component', $component, $id) && ! in_array($component, $schema, true) && class_exists($component)) {
                    $schema[] = $component;
                    $schemaOwners[$component] = $id;
                }
            }
        }

        return [
            'sections' => array_values(array_filter($sections, static fn (string $class): bool => is_a($class, ConfigSection::class, true))),
            'schemaComponents' => $schema,
            'schemaOwners' => $schemaOwners,
        ];
    }
}
