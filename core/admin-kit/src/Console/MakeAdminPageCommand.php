<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Console;

use Illuminate\Console\Command;

/**
 * Scaffolds a declarative `FlexPage` subclass (`shouldRegisterNavigation(): false`, `AuthorizesPage`)
 * and matching Blade template without `@island`.
 */
final class MakeAdminPageCommand extends Command
{
    protected $signature = 'flex:make:admin-page
        {name : Page name (e.g. audit-report, AuditReportPage)}
        {--namespace=App\\Filament\\Pages : Target PHP namespace}
        {--view-prefix=admin : Blade view namespace prefix}
        {--path= : Target directory for the PHP class}
        {--views-path= : Target directory for the Blade view}
        {--force : Overwrite existing files}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Scaffolds a FlexPage admin screen with AzGuard authorization and clean Blade view.';

    public function handle(): int
    {
        $rawName = trim($this->argument('name'));
        $parts = preg_split('/[^a-zA-Z0-9]+/', (string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $rawName));
        $segments = is_array($parts) ? array_values(array_filter($parts, static fn (string $s): bool => $s !== '')) : [];
        if ($segments === []) {
            return $this->failWith('Invalid page name.');
        }

        $kebab = implode('-', array_map('strtolower', $segments));
        $studly = implode('', array_map(static fn (string $s): string => ucfirst(strtolower($s)), $segments));
        if (! str_ends_with($studly, 'Page')) {
            $studly .= 'Page';
        }
        $slug = (string) preg_replace('/-page$/', '', $kebab);

        $rawNs = $this->option('namespace');
        $namespace = is_string($rawNs) && trim($rawNs) !== '' ? trim($rawNs, '\\ ') : 'App\\Filament\\Pages';

        $rawViewPrefix = $this->option('view-prefix');
        $viewPrefix = is_string($rawViewPrefix) && trim($rawViewPrefix) !== '' ? trim($rawViewPrefix) : 'admin';

        $rawPath = $this->option('path');
        $classDir = is_string($rawPath) && trim($rawPath) !== ''
            ? rtrim(trim($rawPath), '/\\')
            : $this->laravel->basePath('app/Filament/Pages');

        $rawViewsPath = $this->option('views-path');
        $viewsDir = is_string($rawViewsPath) && trim($rawViewsPath) !== ''
            ? rtrim(trim($rawViewsPath), '/\\')
            : $this->laravel->basePath('resources/views/filament/pages');

        $classFile = $classDir.'/'.$studly.'.php';
        $viewFile = $viewsDir.'/'.$slug.'.blade.php';

        if (is_file($classFile) && $this->option('force') !== true) {
            return $this->failWith("Admin page already exists at {$classFile} (use --force to overwrite).");
        }

        foreach ([$classDir, $viewsDir] as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return $this->failWith("Unable to create directory '{$dir}'.");
            }
        }

        $title = ucwords(str_replace('-', ' ', $slug));
        $pagePhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use FlexCMS\\AdminKit\\Foundation\\FlexPage;

final class {$studly} extends FlexPage
{
    protected static ?string \$slug = '{$slug}';

    protected static ?string \$azguardKey = '{$slug}';

    protected string \$view = '{$viewPrefix}::pages.{$slug}';

    public function getTitle(): string
    {
        return '{$title}';
    }
}

PHP;

        $blade = <<<'BLADE'
<x-filament-panels::page>
    <div class="space-y-4">
        <h2 class="text-lg font-semibold">{{ $this->getTitle() }}</h2>
    </div>
</x-filament-panels::page>

BLADE;

        file_put_contents($classFile, $pagePhp);
        file_put_contents($viewFile, $blade);

        $payload = [
            'ok' => true,
            'class' => $namespace.'\\'.$studly,
            'slug' => $slug,
            'files' => [$classFile, $viewFile],
        ];
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Created admin page {$namespace}\\{$studly} at {$classFile}");
        }

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
