<?php

declare(strict_types=1);

namespace Flex\Content\Console;

use Flex\Content\Enums\ContentKind;
use Illuminate\Console\Command;

/**
 * Scaffolds a strictly typed code-first FlexCMS Blueprint file under `studio/content-types/`.
 */
final class MakeBlueprintCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:make:blueprint
        {name : Blueprint handle (e.g. article, case-study, site-header)}
        {--kind=collection : ContentKind (single|collection|structure|taxonomy|global)}
        {--route= : Optional route pattern (e.g. /blog/{slug})}
        {--path= : Optional target directory (defaults to studio/content-types)}
        {--force : Overwrite an existing blueprint file}
        {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Scaffolds a code-first FlexCMS Blueprint TypeDefinition file.';

    public function handle(): int
    {
        $rawNameStr = trim($this->argument('name'));
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $rawNameStr));
        $slug = trim($slug, '-_');
        if ($slug === '' || preg_match('/^[a-z][a-z0-9_-]*$/', $slug) !== 1) {
            return $this->failWith('Invalid blueprint name. Use lowercase letters, digits, hyphens, or underscores.');
        }

        $rawKind = $this->option('kind');
        $kind = is_string($rawKind) ? ContentKind::tryFrom(strtolower(trim($rawKind))) : ContentKind::Collection;
        if (! $kind instanceof ContentKind) {
            return $this->failWith('Unknown ContentKind. Allowed: single, collection, structure, taxonomy, global.');
        }

        $snake = str_replace('-', '_', $slug);
        $label = ucwords(str_replace(['-', '_'], ' ', $slug));
        $rawRoute = $this->option('route');
        $routePattern = is_string($rawRoute) && trim($rawRoute) !== ''
            ? trim($rawRoute)
            : ($kind->hasRoute() ? '/'.$slug.'/{slug}' : null);

        $rawPath = $this->option('path');
        $targetDir = is_string($rawPath) && trim($rawPath) !== ''
            ? rtrim(trim($rawPath), '/')
            : $this->laravel->basePath('studio/content-types');

        if (! is_dir($targetDir) && ! mkdir($targetDir, 0755, true) && ! is_dir($targetDir)) {
            return $this->failWith("Unable to create directory: {$targetDir}");
        }

        $filePath = $targetDir.'/'.$slug.'.php';
        if (is_file($filePath) && $this->option('force') !== true) {
            return $this->failWith("Blueprint file already exists: {$filePath} (pass --force to overwrite).");
        }

        $routeCode = $routePattern === null ? 'null' : "'".addslashes($routePattern)."'";
        $kindCase = 'ContentKind::'.$kind->name;
        $code = <<<PHP
<?php

declare(strict_types=1);

use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Content\Enums\ContentKind;

return new TypeDefinition(
    typeKey: 'studio.{$snake}',
    package: 'studio/content-types',
    tablePrefix: 'ct',
    primaryTable: 'ct_{$snake}',
    schemaVersion: 1,
    fields: [
        Field::text('studio.{$snake}.title', 'title', max: 200)->label('Title')->requiredOnCreate()->notNull(),
        Field::slug('studio.{$snake}.slug', 'slug')->label('Slug')->requiredOnCreate(),
        Field::richText('studio.{$snake}.body', 'body')->label('Body'),
        Field::boolean('studio.{$snake}.featured', 'featured')->label('Featured'),
        Field::datetime('studio.{$snake}.published_at', 'published_at')->label('Published At'),
    ],
    tables: ['ct_{$snake}'],
    contentKind: {$kindCase},
    routePattern: {$routeCode},
    label: '{$label}',
    description: 'Code-first {$label} blueprint.',
);

PHP;

        file_put_contents($filePath, $code);

        $result = [
            'ok' => true,
            'typeKey' => 'studio.'.$snake,
            'kind' => $kind->value,
            'routePattern' => $routePattern,
            'file' => $filePath,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Created blueprint studio.{$snake} at {$filePath}");

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode(['ok' => false, 'error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
