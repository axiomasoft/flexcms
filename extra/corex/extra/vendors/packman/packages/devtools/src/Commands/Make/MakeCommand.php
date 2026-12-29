<?php

declare(strict_types=1);

namespace Packman\DevTools\Commands\Make;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Scaffold\ScaffoldProfile;
use Packman\DevTools\Internal\ProjectAutoload;
use Packman\DevTools\Scaffold\Layout;
use Packman\DevTools\Scaffold\Place;
use Packman\DevTools\Scaffold\ScaffoldCollisionException;
use Packman\DevTools\Scaffold\ScaffoldRunner;
use Packman\DevTools\Scaffold\StubStore;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Scaffolds a new package from built-in or custom Packman architecture profiles using StubStore. */
#[Api(since: '1.0')]
#[AsCommand(name: 'make', description: 'Scaffold a package using profile stubs (php-library, laravel-package, packman-plugin, packman-module).')]
final class MakeCommand extends Command
{
    public function __construct(
        private readonly string $defaultRootPath,
        private readonly Layout $layout = new Layout,
        private readonly ScaffoldRunner $runner = new ScaffoldRunner,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Profile name: '.implode(', ', Layout::PROFILES))
            ->addArgument('name', InputArgument::REQUIRED, 'Package name or vendor/package slug.')
            ->addOption('vendor', null, InputOption::VALUE_REQUIRED, 'Override vendor segment.')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Override PSR-4 root namespace.')
            ->addOption('table-prefix', null, InputOption::VALUE_REQUIRED, 'Override table prefix.')
            ->addOption('stubs', null, InputOption::VALUE_REQUIRED, 'Custom stubs directory layered ahead of bundled stubs.')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Base output directory relative to root.', 'packages')
            ->addOption('minimal', null, InputOption::VALUE_NONE, 'Create a module or plugin with only its registration contract.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite existing files.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print planned file paths without writing to disk.')
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Target workspace root.', $this->defaultRootPath);
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawProfile = $input->getArgument('profile');
        $rawName = $input->getArgument('name');
        $rawVendor = $input->getOption('vendor');
        $rawNamespace = $input->getOption('namespace');
        $rawTablePrefix = $input->getOption('table-prefix');
        $rawStubs = $input->getOption('stubs');
        $rawDir = $input->getOption('dir');
        $rawRoot = $input->getOption('root');

        $profile = is_string($rawProfile) ? trim($rawProfile) : '';
        $name = is_string($rawName) ? trim($rawName) : '';
        $vendor = is_string($rawVendor) && $rawVendor !== '' ? $rawVendor : null;
        $namespace = is_string($rawNamespace) && $rawNamespace !== '' ? $rawNamespace : null;
        $tablePrefix = is_string($rawTablePrefix) && $rawTablePrefix !== '' ? $rawTablePrefix : null;
        $stubsOption = is_string($rawStubs) && $rawStubs !== '' ? $rawStubs : null;
        $dir = is_string($rawDir) ? $rawDir : 'packages';
        $rootPath = rtrim(is_string($rawRoot) && $rawRoot !== '' ? $rawRoot : $this->defaultRootPath, '/');
        $force = (bool) $input->getOption('force');
        $dryRun = (bool) $input->getOption('dry-run');

        if ($name === '') {
            $output->writeln('<error>Package name cannot be empty.</error>');

            return self::FAILURE;
        }

        try {
            $scaffoldConfig = self::readScaffoldConfig($rootPath);
            $vendorNamespaces = self::vendorNamespaces($scaffoldConfig);
            $defaultVendor = is_string($scaffoldConfig['default_vendor'] ?? null) && $scaffoldConfig['default_vendor'] !== ''
                ? $scaffoldConfig['default_vendor']
                : 'axiomasoft';

            $place = Place::fromInput(
                name: $name,
                vendorOverride: $vendor,
                baseDirectory: $dir,
                vendorNamespaces: $vendorNamespaces,
                namespaceOverride: $namespace,
                tablePrefixOverride: $tablePrefix,
                defaultVendor: $defaultVendor,
            );

            $files = ProjectAutoload::run($rootPath, function () use ($rootPath, $scaffoldConfig, $stubsOption, $profile, $place, $force, $input): array {
                $layout = $this->resolveLayout($rootPath, $scaffoldConfig, $stubsOption);

                return $layout->filesFor($profile, $place, $force, (bool) $input->getOption('minimal'));
            });
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $output->writeln("<error>{$exception->getMessage()}</error>");

            return self::FAILURE;
        }

        if ($dryRun) {
            foreach ($files as $file) {
                $output->writeln("<comment>PLAN</comment> {$file->relativePath}");
            }
        } else {
            try {
                $written = $this->runner->run($rootPath, static fn (): array => $files);
            } catch (ScaffoldCollisionException $exception) {
                $first = $exception->existingPaths[0] ?? $exception->getMessage();
                $output->writeln("<error>Target file already exists (pass --force to overwrite): {$first}</error>");

                return self::FAILURE;
            }

            foreach ($written as $entry) {
                $output->writeln("<info>CREATE</info> {$entry['relativePath']}");
            }
        }

        $output->writeln(sprintf(
            '<info>Scaffold [%s] for %s (%d files).</info>',
            $profile,
            $place->composerName,
            count($files),
        ));

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private static function readScaffoldConfig(string $rootPath): array
    {
        $manifestPath = $rootPath.'/packman.json';

        if (! is_file($manifestPath)) {
            return [];
        }

        $raw = file_get_contents($manifestPath);

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! is_array($decoded['scaffold'] ?? null)) {
            return [];
        }

        /** @var array<string, mixed> $scaffold */
        $scaffold = $decoded['scaffold'];

        return $scaffold;
    }

    /**
     * @param  array<string, mixed>  $scaffoldConfig
     * @return array<string, string>
     */
    private static function vendorNamespaces(array $scaffoldConfig): array
    {
        $map = Place::DEFAULT_VENDOR_NAMESPACES;
        $configured = $scaffoldConfig['vendor_namespaces'] ?? null;

        if (is_array($configured)) {
            foreach ($configured as $vendor => $namespace) {
                if (is_string($vendor) && $vendor !== '' && is_string($namespace) && $namespace !== '') {
                    $map[$vendor] = $namespace;
                }
            }
        }

        return $map;
    }

    /** @param  array<string, mixed>  $scaffoldConfig */
    private function resolveLayout(string $rootPath, array $scaffoldConfig, ?string $stubsOption): Layout
    {
        $stubRoots = [];

        if ($stubsOption !== null) {
            $stubRoots[] = Layout::absolute($rootPath, $stubsOption);
        }

        $configuredStubs = $scaffoldConfig['stubs_path'] ?? null;

        if (is_string($configuredStubs) && $configuredStubs !== '') {
            $stubRoots[] = Layout::absolute($rootPath, $configuredStubs);
        }

        $customProfiles = [];
        $configuredProfiles = $scaffoldConfig['profiles'] ?? null;

        if (is_array($configuredProfiles)) {
            foreach ($configuredProfiles as $profileClass) {
                if (! is_string($profileClass) || $profileClass === '' || ! class_exists($profileClass) || ! is_subclass_of($profileClass, ScaffoldProfile::class)) {
                    throw new RuntimeException(sprintf(
                        'Configured scaffold profile [%s] must exist and implement %s.',
                        is_string($profileClass) ? $profileClass : get_debug_type($profileClass),
                        ScaffoldProfile::class,
                    ));
                }

                $instance = new $profileClass;
                $customProfiles[] = $instance;
            }
        }

        if ($stubRoots === [] && $customProfiles === []) {
            return $this->layout;
        }

        $stubs = $stubRoots !== []
            ? StubStore::layered(...$stubRoots, ...[StubStore::defaultRoot()])
            : null;

        return new Layout(stubs: $stubs, customProfiles: $customProfiles);
    }
}
