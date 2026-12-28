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
    /**
     * @return array<string, mixed>
     */
    public static function json(string $path): array
    {
        $data = json_decode(self::source($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Expected JSON object');
        }

        /** @var array<string, mixed> $data */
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
        if (preg_match('/^[a-z][a-zA-Z0-9._-]{0,95}$/D', $value) !== 1) {
            throw new RuntimeException('Invalid identifier');
        }

        return $value;
    }

    /**
     * Generate only inside an existing, empty temporary directory outside the repository.
     *
     * @param  array<string, mixed>  $description
     * @return list<string>
     */
    public function generate(array $description, string $variant, string $output): array
    {
        $key = self::identifier(self::reqString($description, 'key'));
        if (preg_match('/^[a-z0-9-]+\.[a-z0-9-]+$/D', $key) !== 1) {
            throw new RuntimeException('Invalid native block key');
        }
        self::identifier($variant);
        $variants = $description['variants'] ?? null;
        $rawFields = $description['fields'] ?? null;
        if (! is_array($variants) || ! isset($variants[$variant]) || ! is_array($rawFields)) {
            throw new RuntimeException('Missing variant or field description');
        }
        $fields = [];
        foreach ($rawFields as $id => $field) {
            self::identifier((string) $id);
            if (is_array($field) && in_array('local', is_array($field['allowedLayers'] ?? null) ? $field['allowedLayers'] : [], true)) {
                $fields[$id] = $field;
            }
        }
        $requiredSlots = self::stringList($description['requiredSlots'] ?? []);
        foreach ($requiredSlots as $slot) {
            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $slot) !== 1) {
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
                'key' => $key, 'schemaVersion' => $description['schemaVersion'] ?? null,
                'viewContract' => $description['viewContract'] ?? null, 'fields' => $fields,
                'variants' => array_map(static fn (array $config): array => ['view' => $config['view']], $native['variants']),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            $variant.'.blade.php' => str_replace(
                ['{{BLOCK_KEY}}', '{{FIELDS}}'],
                [$key, implode("\n", array_map(
                    static fn (string $field): string => '        <span>{{ $point->'.$field.' }}</span>',
                    array_map(self::identifier(...), $requiredSlots),
                ))],
                $template,
            ),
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

    /**
     * Trusted local export adapter; no persistence and no replacement reference collector.
     *
     * @return array<string, mixed>
     */
    public function exportDocument(string $project, SiteScope $scope, ValidatedDocument $validated): array
    {
        $scope->assertSame($validated->document->key->scope->key());
        $placements = [];
        $walk = static function (array $slots, array $parents = []) use (&$walk, &$placements): void {
            foreach ($slots as $slot => $value) {
                if (! is_object($value) || ! property_exists($value, 'placements') || ! is_iterable($value->placements)) {
                    continue;
                }
                foreach ($value->placements as $placement) {
                    if (! is_object($placement)
                        || ! property_exists($placement, 'instance')
                        || ! property_exists($placement, 'type')
                        || ! property_exists($placement, 'schemaVersion')
                        || ! property_exists($placement, 'variant')
                        || ! property_exists($placement, 'slots')) {
                        continue;
                    }
                    $chain = [...$parents, $placement->instance];
                    $placements[] = ['type' => $placement->type, 'schemaVersion' => $placement->schemaVersion,
                        'variant' => $placement->variant, 'location' => ['slot' => $slot, 'instanceChain' => $chain]];
                    if (is_array($placement->slots)) {
                        $walk($placement->slots, $chain);
                    }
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
     *
     * @param  array<string, mixed>  $description
     * @param  array<string, mixed>  $export
     * @return array<string, mixed>
     */
    public function report(array $description, array $export, string $project, string $field, string $root): array
    {
        self::identifier($project);
        $fields = self::reqArray($description, 'fields');
        if (! array_key_exists($field, $fields)) {
            throw new RuntimeException('Unknown changed field');
        }
        $descKey = self::reqString($description, 'key');
        $variants = self::reqArray($description, 'variants');
        $publicData = is_array($description['publicData'] ?? null) ? $description['publicData'] : [];
        $placements = $sections = $copies = [];
        foreach (self::reqArray($export, 'documents') as $document) {
            if (! is_array($document)) {
                continue;
            }
            // Apply project boundary before inspecting any foreign payload.
            if (($document['project'] ?? null) !== $project) {
                continue;
            }
            $docKey = $document['key'] ?? null;
            foreach (is_array($document['placements'] ?? null) ? $document['placements'] : [] as $placement) {
                if (! is_array($placement)) {
                    continue;
                }
                if (($placement['type'] ?? null) === $descKey) {
                    $placements[] = ['document' => $docKey, 'location' => $placement['location'] ?? null,
                        'schemaVersion' => $placement['schemaVersion'] ?? null, 'field' => $field,
                        'variant' => $placement['variant'] ?? 'default'];
                }
            }
            foreach (is_array($document['references'] ?? null) ? $document['references'] : [] as $reference) {
                if (is_array($reference) && ($reference['kind'] ?? null) === 'section') {
                    $sections[] = ['document' => $docKey, 'reference' => $reference];
                }
            }
        }
        foreach (self::reqArray($export, 'copies') as $copy) {
            if (! is_array($copy) || ($copy['project'] ?? null) !== $project) {
                continue;
            }
            $metadata = self::json(self::under($root, self::reqString($copy, 'metadata')));
            if (($metadata['block'] ?? null) !== $descKey) {
                continue;
            }
            $variant = self::reqString($metadata, 'variant');
            $variantMeta = $variants[$variant] ?? null;
            if (! is_array($variantMeta)) {
                throw new RuntimeException('Unknown copy variant');
            }
            $template = self::reqString($copy, 'template');
            $local = self::source(self::under($root, $template));
            $old = self::source(self::under($root, self::reqString($copy, 'previousBase')));
            $new = self::source(self::under($root, self::reqString($copy, 'currentBase')));
            $assets = $metadata['assets'] ?? [];
            if (! is_string($assets) && ! is_array($assets)) {
                throw new RuntimeException('Invalid copy assets');
            }
            /** @var array<string, mixed>|string $assets */
            $expectedBasePath = $variantMeta['basePath'] ?? null;
            $entry = (new CheckOverride)->handle(new OverrideDescriptor(
                block: self::reqString($metadata, 'block'),
                variant: $variant,
                owner: self::reqString($metadata, 'owner'),
                baseRelease: self::reqString($metadata, 'baseRelease'),
                basePath: self::reqString($metadata, 'basePath'),
                baseHash: self::reqString($metadata, 'baseHash'),
                viewContract: self::reqInt($metadata, 'viewContract'),
                assets: $assets,
                overridePath: $template,
                templateSource: $local,
                sourceHash: hash('sha256', $local),
                assetVersion: self::optInt($metadata, 'assetVersion', 1),
                declaredSlots: self::stringList($metadata['requiredSlots'] ?? []),
            ), new ViewContract(
                block: self::reqString($metadata, 'block'),
                variant: $variant,
                version: self::reqInt($description, 'viewContract'),
                requiredSlots: self::stringList($description['requiredSlots'] ?? []),
                requiredInputs: self::stringList($publicData['required'] ?? []),
                currentBaseHash: hash('sha256', $new),
                currentBaseSource: $new,
                previousBaseHash: hash('sha256', $old),
                previousBaseSource: $old,
                assetVersion: self::optInt($description, 'assetVersion', 1),
                expectedBasePath: is_string($expectedBasePath) ? $expectedBasePath : null,
                contractVariables: self::stringList($description['contractVariables'] ?? ['view']),
            ));
            $copies[] = ['project' => $project, 'layer' => $copy['layer'] ?? null, 'compatibility' => $entry->toArray()];
        }

        return ['project' => $project, 'block' => $descKey, 'field' => $field,
            'placements' => $placements, 'sharedSections' => $sections, 'copies' => $copies];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function reqArray(array $data, string $key): array
    {
        $val = $data[$key] ?? null;
        if (! is_array($val)) {
            throw new RuntimeException("Expected array for key '{$key}'");
        }

        return $val;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function reqString(array $data, string $key): string
    {
        $val = $data[$key] ?? null;
        if (! is_string($val)) {
            throw new RuntimeException("Expected string for key '{$key}'");
        }

        return $val;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function reqInt(array $data, string $key): int
    {
        $val = $data[$key] ?? null;
        if (! is_int($val)) {
            throw new RuntimeException("Expected integer for key '{$key}'");
        }

        return $val;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optInt(array $data, string $key, int $default): int
    {
        if (! array_key_exists($key, $data)) {
            return $default;
        }

        return self::reqInt($data, $key);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('Expected string list');
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_scalar($item)) {
                throw new RuntimeException('Expected scalar item in string list');
            }
            $out[] = (string) $item;
        }

        return $out;
    }
}
