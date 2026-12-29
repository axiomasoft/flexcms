<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;
use Composer\InstalledVersions;
use FilesystemIterator;
use FlexCMS\Sites\SitesModule;
use FlexStore\Storefront\StorefrontServiceProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

require_once __DIR__.'/ReadWorkspace.php';
require_once __DIR__.'/../../app/Bridge/Boot/ProfileBootPlan.php';

final readonly class ProfileInput
{
    public function __construct(public string $profile, public string $root, public Workspace $workspace) {}
}

final class CompileProfile
{
    public function handle(ProfileInput $input): ProfileBootPlan
    {
        $profile = $input->profile;
        $root = $input->root;
        $base = __DIR__.'/../../config/platform';
        check(isset($input->workspace->roots[$profile]), 'unsupported profile');
        foreach (['composer.json', 'composer.lock'] as $file) {
            check(hash_file('sha256', "$base/../../editions/".($profile === 'studio' ? 'agency' : $profile)."/$file") === hash_file('sha256', "$root/$file"), "drift $file");
        }
        $lock = readJson("$root/composer.lock");
        $installed = readJson("$root/vendor/composer/installed.json");
        $installedPackages = asArray($installed['packages'] ?? null, 'invalid installed packages');
        $installedNames = [];
        foreach (array_column($installedPackages, 'name') as $pkgName) {
            $installedNames[] = asString($pkgName, 'invalid installed name');
        }
        self::checkPackageDirectories("$root/vendor", $installedNames);
        $packages = asArray($lock['packages'] ?? null, 'invalid lock packages');
        if (($installed['dev'] ?? false) === true) {
            array_push($packages, ...asArray($lock['packages-dev'] ?? null, 'invalid lock packages-dev'));
        }
        $expected = array_column($packages, null, 'name');
        /** @var array<string, string> $map */
        $map = readJson("$base/providers.json");
        $providers = $modules = $writers = [];
        foreach ($installedPackages as $p) {
            $pkg = asArray($p, 'invalid installed entry');
            $name = asString($pkg['name'] ?? null, 'invalid installed name');
            $entry = is_array($expected[$name] ?? null) ? $expected[$name] : null;
            check($entry !== null, "unexpected $name");
            foreach (['version', 'dist', 'extra', 'autoload', 'require', 'type'] as $key) {
                check(($entry[$key] ?? null) === ($pkg[$key] ?? null), "installed $key $name");
            }
            if (preg_match('~^(?:corex|packman|azguard|vaulter|chatom|commerz)/~', $name) === 1) {
                $digest = $input->workspace->origins[$name]['sha256'] ?? null;
                check(is_string($digest), "unknown origin $name");
                self::checkFiles("$root/vendor/$name", $name, $digest);
            }
            unset($expected[$name]);
            $extra = is_array($pkg['extra'] ?? null) ? $pkg['extra'] : [];
            $laravel = is_array($extra['laravel'] ?? null) ? $extra['laravel'] : [];
            $declared = is_array($laravel['providers'] ?? null) ? $laravel['providers'] : [];
            check($declared === (isset($map[$name]) ? [$map[$name]] : []), "provider $name");
            if ($declared !== []) {
                $providers[$name] = asString($declared[0], "provider $name");
            }
            $packman = is_array($extra['packman'] ?? null) ? $extra['packman'] : [];
            if (isset($packman['module'])) {
                $modules[$name] = asString($packman['module'], "module $name");
            }
        }
        check($expected === [], 'missing '.implode(',', array_keys($expected)));
        check(isset($modules['corex/media']), 'missing media module');
        foreach (readJson("$base/writers.json") as $row) {
            $rowArr = asArray($row, 'invalid writer row');
            $key = asString($rowArr[0] ?? null, 'invalid writer key');
            $owner = asString($rowArr[1] ?? null, 'invalid writer owner');
            $profiles = asArray($rowArr[2] ?? null, 'invalid writer profiles');
            if (in_array($profile, $profiles, true)) {
                check(isset($providers[$owner]), "missing writer $owner");
                self::claim($writers, $key, $owner);
            }
        }
        $providers = array_values(array_intersect_key($map, $providers));
        if ($profile === 'store') {
            $providers[] = StorefrontServiceProvider::class;
        }
        if (! class_exists(InstalledVersions::class)) {
            require_once $root.'/vendor/autoload.php';
        }
        require_once __DIR__.'/../../app/Compat/LegacySites/SitesModule.php';
        $owner = asString(readJson("$root/composer.json")['name'] ?? null, 'invalid root composer name');
        /** @var array<string, class-string> $modules */
        $modules[$owner] = SitesModule::class;
        self::claim($writers, 'sites', $owner);
        $schemaMapPath = "$base/schema-map.json";
        check(is_file($schemaMapPath), 'missing schema-map.json');
        $schemaMapSha = hash_file('sha256', $schemaMapPath);
        $lockSha = hash_file('sha256', "$root/composer.lock");
        if ($schemaMapSha === false || $lockSha === false) {
            throw new \RuntimeException('unreadable schema-map.json or composer.lock');
        }

        return new ProfileBootPlan($profile, $providers, $modules, [SitesModule::NODE => SitesModule::RIGHTS], $writers, $lockSha, $schemaMapSha);
    }

    /**
     * @param  list<string>  $names
     */
    private static function checkPackageDirectories(string $vendor, array $names): void
    {
        check(! is_link($vendor), 'symlink vendor');
        $known = array_fill_keys($names, true);
        foreach (new FilesystemIterator($vendor) as $publisher) {
            assert($publisher instanceof \SplFileInfo);
            $prefix = $publisher->getFilename();
            check(! $publisher->isLink(), "symlink $prefix");
            if (! $publisher->isDir() || in_array($prefix, ['composer', 'bin'], true)) {
                continue;
            }
            foreach (new FilesystemIterator($publisher->getPathname()) as $package) {
                assert($package instanceof \SplFileInfo);
                $name = $prefix.'/'.$package->getFilename();
                check(! $package->isLink(), "symlink $name");
                check(! $package->isDir() || isset($known[$name]), "unexpected package $name");
            }
        }
    }

    private static function checkFiles(string $dir, string $name, string $digest): void
    {
        $zip = new ZipArchive;
        check($zip->open("/dist/$digest.zip") === true, "unreadable $name");
        $remaining = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            check(is_string($entryName), "unreadable entry $name");
            assert(is_string($entryName));
            $remaining[substr($entryName, strlen('package/'))] = $i;
        }
        $tree = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            assert($entry instanceof \SplFileInfo);
            $file = substr($entry->getPathname(), strlen($dir) + 1);
            check(! $entry->isLink(), "symlink $name/$file");
            if ($entry->isDir()) {
                continue;
            }
            check($entry->isFile() && isset($remaining[$file]), "unexpected file $name/$file");
            $bytes = $zip->getFromIndex($remaining[$file]);
            check($bytes !== false && hash_file('sha256', $entry->getPathname()) === hash('sha256', $bytes),
                "installed drift $name/$file");
            unset($remaining[$file]);
        }
        $zip->close();
        check($remaining === [], "missing file $name/".array_key_first($remaining));
    }

    /**
     * @param  array<string, string>  $owners
     */
    public static function claim(array &$owners, string $key, string $owner): void
    {
        check(! isset($owners[$key]), "two writers $key");
        $owners[$key] = $owner;
    }
}
