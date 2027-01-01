<?php

declare(strict_types=1);

namespace Flex\AdminKit\Console;

use Illuminate\Console\Command;

/**
 * Scaffolds a standard FlexCMS module skeleton (`composer.json`, `src/<Studly>Module.php`,
 * `src/<Studly>ServiceProvider.php`, `src/Admin/<Studly>PanelContribution.php`).
 */
final class MakeModuleCommand extends Command
{
    /** @var list<string> */
    public const array ALLOWED_LAYERS = ['foundation', 'platform', 'cms'];

    protected $signature = 'flex:make:module
        {name : Module name in kebab-case (e.g. faq, partner-portal)}
        {--prefix= : Table prefix (defaults to first 3 letters)}
        {--layer=cms : Layer in composer.json extra.flexcms.layer (foundation|platform|cms)}
        {--path= : Target root directory (defaults to packages/)}
        {--force : Overwrite existing files}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Scaffolds a declarative FlexCMS module with Packman and AdminKit integration.';

    public function handle(): int
    {
        $rawName = trim($this->argument('name'));
        $parts = preg_split('/[^a-zA-Z0-9]+/', (string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $rawName));
        $segments = is_array($parts) ? array_values(array_filter($parts, static fn (string $s): bool => $s !== '')) : [];
        if ($segments === []) {
            return $this->failWith('Invalid module name.');
        }

        $kebab = implode('-', array_map('strtolower', $segments));
        $studly = implode('', array_map(static fn (string $s): string => ucfirst(strtolower($s)), $segments));

        $rawPrefix = $this->option('prefix');
        $prefix = is_string($rawPrefix) && trim($rawPrefix) !== ''
            ? strtolower(trim($rawPrefix))
            : substr(str_replace('-', '', $kebab), 0, 3);
        if (preg_match('/^[a-z][a-z0-9_]{1,15}$/', $prefix) !== 1) {
            return $this->failWith("Invalid table prefix '{$prefix}'.");
        }

        $rawLayer = $this->option('layer');
        $layer = is_string($rawLayer) ? trim($rawLayer) : '';
        if (! in_array($layer, self::ALLOWED_LAYERS, true)) {
            return $this->failWith(sprintf(
                "Invalid layer '%s'. Allowed layers: %s.",
                $layer,
                implode(', ', self::ALLOWED_LAYERS),
            ));
        }

        $rawPath = $this->option('path');
        $rootDir = is_string($rawPath) && trim($rawPath) !== ''
            ? rtrim(trim($rawPath), '/\\')
            : $this->laravel->basePath('packages');

        $moduleDir = $rootDir.'/'.$kebab;
        if (is_file($moduleDir.'/composer.json') && $this->option('force') !== true) {
            return $this->failWith("Module already exists at {$moduleDir} (use --force to overwrite).");
        }

        $dirs = [
            $moduleDir.'/src/Admin',
            $moduleDir.'/resources/views',
        ];
        foreach ($dirs as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return $this->failWith("Unable to create directory '{$dir}'.");
            }
        }

        $namespace = "Flex\\{$studly}";
        $composer = [
            'name' => "flexcms/{$kebab}",
            'description' => "FlexCMS {$studly} module",
            'type' => 'library',
            'license' => 'proprietary',
            'require' => [
                'php' => '>=8.5 <8.7',
                'flexcms/admin-kit' => '^2.0',
                'flexcms/foundation' => '^2.0',
                'flexcms/panels' => '^2.0',
                'axiomasoft/packman-modules' => '^0.1',
            ],
            'autoload' => [
                'psr-4' => [
                    $namespace.'\\' => 'src/',
                ],
            ],
            'extra' => [
                'laravel' => [
                    'providers' => ["{$namespace}\\{$studly}ServiceProvider"],
                ],
                'packman' => [
                    'module' => "{$namespace}\\{$studly}Module",
                ],
                'flexcms' => [
                    'layer' => $layer,
                ],
            ],
        ];

        $modulePhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use {$namespace}\\Admin\\{$studly}PanelContribution;
use Flex\\Foundation\\Modules\\Contracts\\WithPanelContributions;
use Packman\\Modules\\Contracts\\Definition\\ModuleDefinition;
use Packman\\Modules\\Data\\Lifecycle\\ModuleManifest;

final class {$studly}Module extends ModuleDefinition implements WithPanelContributions
{
    public const string NAME = 'flexcms/{$kebab}';

    public const string TABLE_PREFIX = '{$prefix}';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('{$studly}')
            ->description('FlexCMS {$studly} module')
            ->tablePrefix(self::TABLE_PREFIX)
            ->components([]);
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [{$studly}PanelContribution::class];
    }
}

PHP;

        $providerPhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use {$namespace}\\Admin\\{$studly}PanelContribution;
use Flex\\Panels\\Registries\\PanelContributionRegistry;
use Illuminate\\Support\\ServiceProvider;

final class {$studly}ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (class_exists(PanelContributionRegistry::class)) {
            \$this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry \$registry): void {
                \$registry->register({$studly}PanelContribution::contribution());
            });
        }
    }

    public function boot(): void
    {
        if (\$this->app->bound('view')) {
            \$this->loadViewsFrom(__DIR__.'/../resources/views', '{$kebab}');
        }
    }
}

PHP;

        $contributionPhp = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin;

use Flex\\Panels\\Contracts\\ContributesToPanel;
use Flex\\Panels\\Data\\PanelContribution;

final class {$studly}PanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/{$kebab}',
            panels: ['admin'],
        );
    }
}

PHP;

        $files = [
            $moduleDir.'/composer.json',
            $moduleDir.'/src/'.$studly.'Module.php',
            $moduleDir.'/src/'.$studly.'ServiceProvider.php',
            $moduleDir.'/src/Admin/'.$studly.'PanelContribution.php',
        ];
        file_put_contents($files[0], json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        file_put_contents($files[1], $modulePhp);
        file_put_contents($files[2], $providerPhp);
        file_put_contents($files[3], $contributionPhp);

        $payload = [
            'ok' => true,
            'module' => "flexcms/{$kebab}",
            'layer' => $layer,
            'directory' => $moduleDir,
            'files' => $files,
        ];
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Created module flexcms/{$kebab} in {$moduleDir}");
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
