<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;
use Composer\InstalledVersions;
use FilesystemIterator;
use FlexCMS\Sites\SitesModule;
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
        $base = __DIR__.'/../../profiles';
        check(isset($input->workspace->roots[$profile]), 'unsupported profile');
        foreach (['composer.json', 'composer.lock'] as $file) {
            check(hash_file('sha256', "$base/$profile/$file") === hash_file('sha256', "$root/$file"), "drift $file");
        }
        $lock = readJson("$root/composer.lock");
        $installed = readJson("$root/vendor/composer/installed.json");
        self::checkPackageDirectories("$root/vendor", array_column($installed['packages'], 'name'));
        $packages = $lock['packages'];
        if ($installed['dev']) {
            array_push($packages, ...$lock['packages-dev']);
        }
        $expected = array_column($packages, null, 'name');
        $map = readJson("$base/providers.json");
        $providers = $modules = $writers = [];
        foreach ($installed['packages'] as $p) {
            $name = $p['name'];
            $entry = $expected[$name] ?? null;
            check((bool) $entry, "unexpected $name");
            foreach (['version', 'dist', 'extra', 'autoload', 'require', 'type'] as $key) {
                check(($entry[$key] ?? null) == ($p[$key] ?? null), "installed $key $name");
            }
            if (str_starts_with($name, 'axiomasoft/')) {
                $digest = $input->workspace->origins[$name]['sha256'] ?? null;
                check(isset($digest), "unknown origin $name");
                self::checkFiles("$root/vendor/$name", $name, $digest);
            }
            unset($expected[$name]);
            $declared = $p['extra']['laravel']['providers'] ?? [];
            check($declared === (isset($map[$name]) ? [$map[$name]] : []), "provider $name");
            if ($declared) {
                $providers[$name] = $declared[0];
            }
            if (isset($p['extra']['packman']['module'])) {
                $modules[$name] = $p['extra']['packman']['module'];
            }
        }
        check(! $expected, 'missing '.implode(',', array_keys($expected)));
        check(isset($modules['axiomasoft/corex-media']), 'missing media module');
        foreach (readJson("$base/writers.json") as [$key,$owner,$profiles]) {
            if (in_array($profile, $profiles, true)) {
                check(isset($providers[$owner]), "missing writer $owner");
                self::claim($writers, $key, $owner);
            }
        }
        $providers = array_values(array_intersect_key($map, $providers));
        if ($profile === 'store') {
            $providers[] = 'FlexStore\\Storefront\\StorefrontServiceProvider';
        }
        if (! class_exists(InstalledVersions::class)) {
            require_once $root.'/vendor/autoload.php';
        }
        require_once __DIR__.'/../../packages/sites/src/SitesModule.php';
        $owner = readJson("$root/composer.json")['name'];
        $modules[$owner] = SitesModule::class;
        self::claim($writers, 'sites', $owner);
        $schemaMapPath = "$base/schema-map.json";
        check(is_file($schemaMapPath), 'missing schema-map.json');
        $schemaMapSha = hash_file('sha256', $schemaMapPath);
        check(is_string($schemaMapSha), 'unreadable schema-map.json');

        return new ProfileBootPlan($profile, $providers, $modules, [SitesModule::NODE => SitesModule::RIGHTS], $writers, hash_file('sha256', "$root/composer.lock"), $schemaMapSha);
    }

    private static function checkPackageDirectories(string $vendor, array $names): void
    {
        check(! is_link($vendor), 'symlink vendor');
        $known = array_fill_keys($names, true);
        foreach (new FilesystemIterator($vendor) as $publisher) {
            $prefix = $publisher->getFilename();
            check(! $publisher->isLink(), "symlink $prefix");
            if (! $publisher->isDir() || in_array($prefix, ['composer', 'bin'], true)) {
                continue;
            }
            foreach (new FilesystemIterator($publisher->getPathname()) as $package) {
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
            $remaining[substr($zip->getNameIndex($i), strlen('package/'))] = $i;
        }
        $tree = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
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
        check(! $remaining, "missing file $name/".array_key_first($remaining));
    }

    public static function claim(array &$owners, string $key, string $owner): void
    {
        check(! isset($owners[$key]), "two writers $key");
        $owners[$key] = $owner;
    }
}
