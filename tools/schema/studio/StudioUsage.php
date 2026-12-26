<?php

declare(strict_types=1);

namespace FlexCMS\SchemaTool\Studio;

use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Themes\CheckOverride;
use FlexCMS\Sites\SiteScope;
use RuntimeException;

/** Local, read-only release inspection of prepared descriptions and reference exports. */
final class StudioUsage
{
    public static function json(string $path): array
    {
        $data = json_decode(self::source($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Expected JSON object');
        }

        return $data;
    }

    private static function source(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Missing source: '.$path);
        }

        return (string) file_get_contents($path);
    }

    private static function identifier(string $value): string
    {
        if (! preg_match('/^[a-z][a-zA-Z0-9._-]{0,95}$/D', $value)) {
            throw new RuntimeException('Invalid identifier');
        }

        return $value;
    }

    /** Generate only inside an existing, empty temporary directory outside the repository. */
    public function generate(array $description, string $variant, string $output): array
    {
        $key = self::identifier($description['key']);
        if (! preg_match('/^[a-z0-9-]+\.[a-z0-9-]+$/D', $key)) {
            throw new RuntimeException('Invalid native block key');
        }
        self::identifier($variant);
        if (! isset($description['variants'][$variant]) || ! is_array($description['fields'])) {
            throw new RuntimeException('Missing variant or field description');
        }
        $fields = [];
        foreach ($description['fields'] as $id => $field) {
            self::identifier($id);
            if (in_array('local', $field['allowedLayers'] ?? [], true)) {
                $fields[$id] = $field;
            }
        }
        foreach ($description['requiredSlots'] ?? [] as $slot) {
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $slot)) {
                throw new RuntimeException('Unsupported view property');
            }
        }
        $template = self::source(__DIR__.'/block.blade.stub');
        $real = realpath($output);
        $temp = realpath(sys_get_temp_dir());
        $repo = dirname(__DIR__, 3);
        if ($real === false || is_link($output) || ! str_starts_with($real, $temp.'/')
            || str_starts_with($real.'/', $repo.'/') || scandir($real) !== ['.', '..']) {
            throw new RuntimeException('Output must be an empty temporary directory outside the repository');
        }
        $native = $description;
        unset($native['contractVariables']);
        $native['fields'] = $fields;
        // Both entries explicitly use the generated view; CompileBlocks requires default.
        $native['variants'] = array_fill_keys(array_unique(['default', $variant]), [
            'view' => $variant.'.blade.php', 'css' => [],
        ]);
        $native['baseCss'] = [];
        $class = str_replace(['.', '-'], '_', $key);
        $files = [
            'Definition.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Studio\\Generated\\{$class};\n\nfinal class Definition\n{\n    public static function describe(): array\n    {\n        return ".var_export($native, true).";\n    }\n}\n",
            'block.json' => json_encode([
                'key' => $key, 'schemaVersion' => $description['schemaVersion'],
                'viewContract' => $description['viewContract'], 'fields' => $fields,
                'variants' => array_map(static fn (array $config): array => ['view' => $config['view']], $native['variants']),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            $variant.'.blade.php' => str_replace(['{{BLOCK_KEY}}', '{{FIELDS}}'], [$key, implode("\n", array_map(static fn (string $field): string => '        <span>{{ $point->'.$field.' }}</span>', array_map(self::identifier(...), $description['requiredSlots'] ?? [])))], $template),
        ];
        // Exclusive creation protects against collisions, including concurrent generation.
        $created = [];
        try {
            foreach ($files as $name => $source) {
                $path = $real.'/'.$name;
                $handle = @fopen($path, 'x');
                if ($handle === false) {
                    throw new RuntimeException('Name conflict: '.$name);
                }
                $created[] = $path;
                try {
                    if (fwrite($handle, $source) !== strlen($source)) {
                        throw new RuntimeException('Incomplete scaffold write');
                    }
                } finally {
                    fclose($handle);
                }
            }
        } catch (\Throwable $e) {
            foreach ($created as $path) {
                unlink($path);
            }
            throw $e;
        }

        return array_keys($files);
    }

    /** Trusted local export adapter; no persistence and no replacement reference collector. */
    public function exportDocument(string $project, SiteScope $scope, ValidatedDocument $validated): array
    {
        $scope->assertSame($validated->document->key->scope->key());
        $placements = [];
        $walk = static function (array $slots, array $parents = []) use (&$walk, &$placements): void {
            foreach ($slots as $slot => $value) {
                foreach ($value->placements as $placement) {
                    $chain = [...$parents, $placement->instance];
                    $placements[] = ['type' => $placement->type, 'schemaVersion' => $placement->schemaVersion,
                        'variant' => $placement->variant, 'location' => ['slot' => $slot, 'instanceChain' => $chain]];
                    $walk($placement->slots, $chain);
                }
            }
        };
        if ($validated->document->body instanceof PageBody) {
            $walk($validated->document->body->slots);
        }

        return ['project' => $project, 'key' => $validated->document->key->storageKey(),
            'placements' => $placements, 'references' => (new CollectReferences)->handle($scope, $validated)->toArray()];
    }

    private static function under(string $root, string $relative): string
    {
        $root = realpath($root);
        $path = $root === false ? false : realpath($root.'/'.$relative);
        if ($path === false || ! str_starts_with($path, $root.'/')) {
            throw new RuntimeException('Missing or escaping source: '.$relative);
        }

        return $path;
    }

    /**
     * Documents contain placements exported from validated documents and the unmodified
     * CollectReferences::handle()->toArray() result. This CLI never loads executable definitions.
     */
    public function report(array $description, array $export, string $project, string $field, string $root): array
    {
        self::identifier($project);
        if (! array_key_exists($field, $description['fields'])) {
            throw new RuntimeException('Unknown changed field');
        }
        $placements = $sections = $copies = [];
        foreach ($export['documents'] as $document) {
            // Apply project boundary before inspecting any foreign payload.
            if ($document['project'] !== $project) {
                continue;
            }
            foreach ($document['placements'] as $placement) {
                if ($placement['type'] === $description['key']) {
                    $placements[] = ['document' => $document['key'], 'location' => $placement['location'],
                        'schemaVersion' => $placement['schemaVersion'], 'field' => $field,
                        'variant' => $placement['variant'] ?? 'default'];
                }
            }
            foreach ($document['references'] as $reference) {
                if ($reference['kind'] === 'section') {
                    $sections[] = ['document' => $document['key'], 'reference' => $reference];
                }
            }
        }
        foreach ($export['copies'] as $copy) {
            if ($copy['project'] !== $project) {
                continue;
            }
            $metadata = self::json(self::under($root, $copy['metadata']));
            if ($metadata['block'] !== $description['key']) {
                continue;
            }
            $variant = $metadata['variant'];
            if (! isset($description['variants'][$variant])) {
                throw new RuntimeException('Unknown copy variant');
            }
            $local = self::source(self::under($root, $copy['template']));
            $old = self::source(self::under($root, $copy['previousBase']));
            $new = self::source(self::under($root, $copy['currentBase']));
            $entry = (new CheckOverride)->handle(new OverrideDescriptor(
                block: $metadata['block'], variant: $variant, owner: $metadata['owner'],
                baseRelease: $metadata['baseRelease'], basePath: $metadata['basePath'],
                baseHash: $metadata['baseHash'], viewContract: $metadata['viewContract'],
                assets: $metadata['assets'], overridePath: $copy['template'],
                templateSource: $local, sourceHash: hash('sha256', $local),
                assetVersion: $metadata['assetVersion'] ?? 1,
                declaredSlots: array_values(array_map('strval', $metadata['requiredSlots'] ?? [])),
            ), new ViewContract(
                block: $metadata['block'], variant: $variant, version: $description['viewContract'],
                requiredSlots: $description['requiredSlots'] ?? [],
                requiredInputs: $description['publicData']['required'] ?? [],
                currentBaseHash: hash('sha256', $new), currentBaseSource: $new,
                previousBaseHash: hash('sha256', $old), previousBaseSource: $old,
                assetVersion: $description['assetVersion'] ?? 1,
                expectedBasePath: $description['variants'][$variant]['basePath'],
                contractVariables: $description['contractVariables'] ?? ['view'],
            ));
            $copies[] = ['project' => $project, 'layer' => $copy['layer'], 'compatibility' => $entry->toArray()];
        }

        return ['project' => $project, 'block' => $description['key'], 'field' => $field,
            'placements' => $placements, 'sharedSections' => $sections, 'copies' => $copies];
    }
}
