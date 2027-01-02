<?php

declare(strict_types=1);

namespace Flex\Content\Console;

use Flex\Render\Compiler\BlockDefinitionCompiler;
use Illuminate\Console\Command;

/**
 * Scaffolds a declarative FlexCMS block (`Definition.php`, `views/default.blade.php`, `assets/default.css`)
 * under `studio/blocks/<StudlyName>/` conforming strictly to `TemplateGuard` purity rules.
 */
final class MakeBlockCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:make:block
        {name : Block name (e.g. feature-grid, FeatureGrid)}
        {--slot=main : Allowed slot name (default: main)}
        {--prefix=studio : Block key prefix (default: studio)}
        {--path= : Optional blocks root directory (defaults to studio/blocks)}
        {--force : Overwrite existing block files}
        {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Scaffolds a declarative FlexCMS block with Definition.php, Blade template, and scoped CSS.';

    public function handle(): int
    {
        $rawNameStr = trim($this->argument('name'));
        $parts = preg_split('/[^a-zA-Z0-9]+/', (string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $rawNameStr));
        $segments = is_array($parts) ? array_values(array_filter($parts, static fn (string $s): bool => $s !== '')) : [];

        if ($segments === []) {
            return $this->failWith('Invalid block name. Provide a name such as feature-grid or FeatureGrid.');
        }

        $studly = implode('', array_map(static fn (string $s): string => ucfirst(strtolower($s)), $segments));
        $kebab = implode('-', array_map(strtolower(...), $segments));

        $rawPrefix = $this->option('prefix');
        $prefix = is_string($rawPrefix) && preg_match('/^[a-z][a-z0-9_-]*$/', trim($rawPrefix)) === 1
            ? trim($rawPrefix)
            : 'studio';

        $rawSlot = $this->option('slot');
        $slot = is_string($rawSlot) && preg_match('/^[a-z][a-z0-9_-]*$/', trim($rawSlot)) === 1
            ? trim($rawSlot)
            : 'main';

        $blockKey = $prefix.'.'.$kebab;
        if (! BlockDefinitionCompiler::acceptsKey($blockKey)) {
            return $this->failWith("invalid_block_key:{$blockKey}");
        }
        $rawPath = $this->option('path');
        $rootDir = is_string($rawPath) && trim($rawPath) !== ''
            ? rtrim(trim($rawPath), '/')
            : $this->laravel->basePath('studio/blocks');

        $blockDir = $rootDir.'/'.$studly;
        $viewsDir = $blockDir.'/views';
        $assetsDir = $blockDir.'/assets';

        if (is_file($blockDir.'/Definition.php') && $this->option('force') !== true) {
            return $this->failWith("Block already exists at {$blockDir} (pass --force to overwrite).");
        }

        foreach ([$blockDir, $viewsDir, $assetsDir] as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return $this->failWith("Unable to create directory: {$dir}");
            }
        }

        $definitionPhp = <<<PHP
<?php

declare(strict_types=1);

namespace Studio\\Blocks\\{$studly};

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => '{$blockKey}',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => '{$slot}',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 160, 'required' => true],
                'body' => ['type' => 'text', 'max' => 1000, 'nullable' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['heading'], 'optional' => ['body']],
        ];
    }
}

PHP;

        $bladeTemplate = <<<BLADE
<section class="fx-block fx-block--{$kebab}">
    <h2 class="fx-block__heading">{{ \$view->heading }}</h2>
    @if (isset(\$view->body) && \$view->body !== '')
        <p class="fx-block__body">{{ \$view->body }}</p>
    @endif
</section>

BLADE;

        $css = <<<CSS
.fx-block--{$kebab} {
    padding-block: var(--site-space-lg, 2rem);
}

.fx-block--{$kebab} .fx-block__heading {
    margin: 0 0 0.75rem;
    color: var(--site-ink, #111827);
}

CSS;

        $files = [
            $blockDir.'/Definition.php',
            $viewsDir.'/default.blade.php',
            $assetsDir.'/default.css',
        ];
        file_put_contents($files[0], $definitionPhp);
        file_put_contents($files[1], $bladeTemplate);
        file_put_contents($files[2], $css);

        $payload = [
            'ok' => true,
            'key' => $blockKey,
            'slot' => $slot,
            'directory' => $blockDir,
            'files' => $files,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Created declarative block {$blockKey} in {$blockDir}");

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
