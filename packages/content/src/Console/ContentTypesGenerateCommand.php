<?php

declare(strict_types=1);

namespace Flex\Content\Console;

use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Illuminate\Console\Command;

/**
 * Generates strictly typed PHP 8.5 readonly DTO classes and Draft 2020-12 JSON Schemas
 * from all registered code-first FlexCMS Blueprints.
 */
final class ContentTypesGenerateCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:content:types
        {--source= : Optional blueprint directory to scan in addition to registered Blueprints}
        {--output= : Output directory for generated PHP DTOs (defaults to studio/content-types/Generated)}
        {--schema-dir= : Optional output directory for Draft 2020-12 JSON Schemas}
        {--namespace=Studio\\ContentTypes\\Generated : PHP namespace for generated DTO classes}
        {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Generates strictly typed PHP 8.5 DTOs and JSON Schemas from registered code-first Blueprints.';

    public function handle(BlueprintRegistry $registry, BlueprintTypeGenerator $generator): int
    {
        $rawSource = $this->option('source');
        if (is_string($rawSource) && trim($rawSource) !== '') {
            $registry->discoverFromDirectory(trim($rawSource));
        }

        $rawOutput = $this->option('output');
        $outputDir = is_string($rawOutput) && trim($rawOutput) !== ''
            ? rtrim(trim($rawOutput), '/')
            : $this->laravel->basePath('studio/content-types/Generated');

        $rawSchemaDir = $this->option('schema-dir');
        $schemaDir = is_string($rawSchemaDir) && trim($rawSchemaDir) !== ''
            ? rtrim(trim($rawSchemaDir), '/')
            : null;

        $rawNs = $this->option('namespace');
        $namespace = is_string($rawNs) && trim($rawNs) !== ''
            ? trim($rawNs)
            : 'Studio\\ContentTypes\\Generated';

        $definitions = $registry->all();
        $generated = [];

        if ($definitions !== [] && ! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }
        if ($definitions !== [] && $schemaDir !== null && ! is_dir($schemaDir)) {
            mkdir($schemaDir, 0755, true);
        }

        foreach ($definitions as $def) {
            $className = $generator->classNameFor($def);
            $dtoPath = $outputDir.'/'.$className.'.php';
            file_put_contents($dtoPath, $generator->generatePhpDto($def, $namespace));

            $schemaPath = null;
            if ($schemaDir !== null) {
                $safeKey = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $def->typeKey);
                $schemaPath = $schemaDir.'/'.(is_string($safeKey) ? $safeKey : $className).'.schema.json';
                file_put_contents(
                    $schemaPath,
                    json_encode($generator->generateJsonSchema($def), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
                );
            }

            $generated[] = [
                'typeKey' => $def->typeKey,
                'kind' => $def->contentKind->value,
                'class' => $namespace.'\\'.$className,
                'dtoFile' => $dtoPath,
                'schemaFile' => $schemaPath,
            ];
        }

        $payload = [
            'ok' => true,
            'count' => count($generated),
            'generated' => $generated,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info(sprintf('Generated %d Blueprint DTO(s) in %s', count($generated), $outputDir));

        return self::SUCCESS;
    }
}
