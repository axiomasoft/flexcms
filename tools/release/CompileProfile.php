<?php
declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;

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
        foreach (['composer.json','composer.lock'] as $file) {
            check(hash_file('sha256', "$base/$profile/$file") === hash_file('sha256', "$root/$file"), "drift $file");
        }
        $lock = readJson("$root/composer.lock");
        $installed = readJson("$root/vendor/composer/installed.json");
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
            check((bool)$entry, "unexpected $name");
            foreach (['version','dist','extra','autoload','require','type'] as $key) {
                check(($entry[$key] ?? null) == ($p[$key] ?? null), "installed $key $name");
            }
            if (isset($input->workspace->origins[$name])) {
                $digest = $input->workspace->origins[$name]['sha256'];
                $zip = new \ZipArchive;
                check($zip->open("/dist/$digest.zip") === true, "unreadable $name");
                for ($i = 0; $i < $zip->numFiles; ++$i) {
                    $file = substr($zip->getNameIndex($i), strlen('package/'));
                    check(hash_file('sha256', "$root/vendor/$name/$file") === hash('sha256', $zip->getFromIndex($i)), "installed drift $name/$file");
                }
                $zip->close();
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
        check(!$expected, 'missing '.implode(',', array_keys($expected)));
        check(isset($modules['axiomasoft/corex-media']), 'missing media module');
        foreach (readJson("$base/writers.json") as [$key,$owner,$profiles]) {
            if (in_array($profile, $profiles, true)) {
                check(isset($providers[$owner]), "missing writer $owner");
                self::claim($writers, $key, $owner);
            }
        }
        $providers = array_values(array_intersect_key($map, $providers));
        if ($profile === 'store') {
            $providers[] = 'App\\Bridge\\Boot\\StorefrontServiceProvider';
        }
        return new ProfileBootPlan($profile, $providers, $modules, [], $writers, hash_file('sha256', "$root/composer.lock"));
    }

    public static function claim(array &$owners, string $key, string $owner): void
    {
        check(!isset($owners[$key]), "two writers $key");
        $owners[$key] = $owner;
    }
}
