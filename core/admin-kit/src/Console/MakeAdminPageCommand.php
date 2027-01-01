<?php

declare(strict_types=1);

namespace Flex\AdminKit\Console;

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
        {--module=app/admin : Module ID for the generated PanelContribution}
        {--group=system : Navigation group ID for the generated NavItemContribution}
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
        if (preg_match('/^[a-z0-9._-]+$/i', $viewPrefix) !== 1) {
            return $this->failWith("Invalid view prefix '{$viewPrefix}'.");
        }

        $rawModule = $this->option('module');
        $moduleId = is_string($rawModule) && trim($rawModule) !== '' ? trim($rawModule) : 'app/admin';
        if (preg_match('/^[a-z0-9._\/-]+$/i', $moduleId) !== 1) {
            return $this->failWith("Invalid module ID '{$moduleId}'.");
        }

        $rawGroup = $this->option('group');
        $groupId = is_string($rawGroup) && trim($rawGroup) !== '' ? trim($rawGroup) : 'system';
        if (preg_match('/^[a-z0-9._-]+$/i', $groupId) !== 1) {
            return $this->failWith("Invalid navigation group '{$groupId}'.");
        }

        $rawPath = $this->option('path');
        $classDir = is_string($rawPath) && trim($rawPath) !== ''
            ? rtrim(trim($rawPath), '/\\')
            : $this->laravel->basePath('app/Filament/Pages');

        $rawViewsPath = $this->option('views-path');
        $viewsDir = is_string($rawViewsPath) && trim($rawViewsPath) !== ''
            ? rtrim(trim($rawViewsPath), '/\\')
            : $this->laravel->basePath('resources/views/filament/pages');

        $baseStudly = (string) preg_replace('/Page$/', '', $studly);
        if ($baseStudly === '') {
            $baseStudly = $studly;
        }
        $contributionStudly = $baseStudly.'PanelContribution';

        $classFile = $classDir.'/'.$studly.'.php';
        $viewFile = $viewsDir.'/'.$slug.'.blade.php';
        $contributionFile = $classDir.'/'.$contributionStudly.'.php';

        if ($this->option('force') !== true) {
            if (is_file($classFile)) {
                return $this->failWith("Admin page already exists at {$classFile} (use --force to overwrite).");
            }
            if (is_file($contributionFile)) {
                return $this->failWith("Panel contribution already exists at {$contributionFile} (use --force to overwrite).");
            }
        }

        foreach ([$classDir, $viewsDir] as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return $this->failWith("Unable to create directory '{$dir}'.");
            }
        }

        $title = ucwords(str_replace('-', ' ', $slug));
        $navItemId = $viewPrefix.'.'.$slug;
        $pageClass = $namespace.'\\'.$studly;
        $contributionClass = $namespace.'\\'.$contributionStudly;

        $pagePhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Flex\\AdminKit\\Foundation\\FlexPage;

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

        $contributionPhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Flex\\Panels\\Contracts\\ContributesToPanel;
use Flex\\Panels\\Data\\NavItemContribution;
use Flex\\Panels\\Data\\NavTarget;
use Flex\\Panels\\Data\\PanelContribution;

final class {$contributionStudly} implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: '{$moduleId}',
            pages: [
                {$studly}::class,
            ],
            navItems: [
                new NavItemContribution(
                    id: '{$navItemId}',
                    groupId: '{$groupId}',
                    labelKey: '{$viewPrefix}::nav.{$slug}',
                    target: NavTarget::page({$studly}::class),
                    fallbackLabel: '{$title}',
                ),
            ],
        );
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
        file_put_contents($contributionFile, $contributionPhp);

        $payload = [
            'ok' => true,
            'class' => $pageClass,
            'contributionClass' => $contributionClass,
            'slug' => $slug,
            'files' => [$classFile, $viewFile, $contributionFile],
            'panelContribution' => [
                'moduleId' => $moduleId,
                'pages' => [$pageClass],
                'navItemId' => $navItemId,
                'groupId' => $groupId,
            ],
        ];
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Created admin page {$pageClass} at {$classFile}");
            $this->info("Created panel contribution {$contributionClass} at {$contributionFile}");
            $this->line("Register {$contributionClass}::contribution() in PanelContributionRegistry or your module's panelContributions().");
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
