<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use RuntimeException;

function readJson(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function check(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}

final readonly class Workspace
{
    public function __construct(public array $origins, public array $roots) {}
}

final class ReadWorkspace
{
    public function read(string $mapPath): Workspace
    {
        $base = dirname($mapPath);
        $origins = readJson("$base/origins.json");
        $units = readJson($mapPath);
        $locks = readJson("$base/locks.json");
        $seen = [];
        foreach ($units as $repo => $unit) {
            check($unit['url'] === "https://github.com/axiomasoft/$repo.git"
                && preg_match('/^[a-f0-9]{40}$/D', $unit['commit']), "source $repo");
            if ($unit['ecosystem'] === 'pnpm') {
                check($repo === 'themeon' && $unit['packages'] === ['css' => '@themeply/css'], 'npm origin');

                continue;
            }
            $pins = $unit['packagePins'] ?? [];
            foreach ($unit['packages'] as $dir => $name) {
                $fact = $origins[$name] ?? null;
                $expectedCommit = $pins[$name]['commit'] ?? $unit['commit'];
                $expectedVersion = $pins[$name]['version'] ?? $unit['version'];
                check(! isset($seen[$name]) && $fact && $fact['path'] === "packages/$dir"
                    && preg_match('/^[a-f0-9]{40}$/D', (string) $expectedCommit)
                    && $fact['url'] === $unit['url'] && $fact['commit'] === $expectedCommit
                    && $fact['version'] === $expectedVersion && $fact['license'] === 'MIT'
                    && $expectedVersion !== '0.0.0', "origin $name");
                $seen[$name] = true;
            }
        }
        check(! array_diff_key($origins, $seen), 'incomplete workspace');
        check(hash_file('sha256', '/dist/packages.json') === trim(file_get_contents("$base/repository.sha256")), 'repository drift');
        check($origins === readJson('/dist/origins.json'), 'origin drift');
        $withdrawn = is_file('/dist/withdrawn.json') ? readJson('/dist/withdrawn.json') : [];
        $roots = [];
        $baseline = [];
        foreach (['cms', 'store', 'studio'] as $profile) {
            $root = readJson("$base/$profile/composer.json");
            check($root['repositories'] === [['type' => 'composer', 'url' => 'file:///dist', 'only' => ['axiomasoft/*']]]
                && $root['extra']['laravel']['dont-discover'] === ['*']
                && ! isset($root['scripts']) && $root['config']['allow-plugins'] === false, "root $profile");
            foreach ($root['require'] as $name => $constraint) {
                if (str_starts_with($name, 'axiomasoft/')) {
                    check(isset($origins[$name]) && $constraint === $origins[$name]['version'], "constraint $name");
                    $digest = $origins[$name]['sha256'];
                    check(! in_array($digest, $withdrawn, true), "withdrawn $name");
                    check(hash_file('sha256', "/dist/$digest.zip") === $digest, "dist $name");
                    check(hash_file('sha1', "/dist/$digest.zip") === ($origins[$name]['sha1'] ?? null), "dist shasum $name");
                }
            }
            $roots[$profile] = $root['require'];
            $lock = "$base/$profile/composer.lock";
            check(is_file($lock) && hash_file('sha256', $lock) === $locks[$profile], "unknown lock $profile");
            $data = readJson($lock);
            self::validate($profile, [...$data['packages'], ...$data['packages-dev']], $origins, $root['require']);
            $resolved = array_column($data['packages'], null, 'name');
            if ($profile === 'cms') {
                $baseline = $resolved;
            } else {
                $extra = $profile === 'studio' ? ['symfony/yaml'] : [
                    'axiomasoft/commerz', 'axiomasoft/commerz-catalog', 'axiomasoft/commerz-inventory',
                    'axiomasoft/commerz-pricing', 'axiomasoft/commerz-sales', 'axiomasoft/commerz-shipping',
                ];
                check(array_keys(array_diff_key($resolved, $baseline)) === $extra, "delta $profile");
                foreach ($baseline as $name => $package) {
                    check(($resolved[$name] ?? null) === $package, "shared package $name");
                }
            }
        }
        foreach (['store', 'studio'] as $derived) {
            check(! array_diff_assoc($roots['cms'], $roots[$derived]), "shared constraints $derived");
        }

        return new Workspace($origins, $roots);
    }

    public static function validate(string $profile, array $packages, array $origins, array $requirements): void
    {
        $edges = [];
        foreach ($packages as $p) {
            $name = $p['name'];
            check(! isset($edges[$name]) && ($p['dist']['type'] ?? '') === 'zip'
                && ($p['source']['type'] ?? null) !== 'path'
                && ! in_array($p['type'], ['composer-plugin', 'composer-installer'], true)
                && ! preg_match('/^v?0\.0\.0(?:$|[-+])|dev/i', $p['version']), "invalid package $name");
            check(! preg_match('~flex-?crm|^products/|^axiomasoft/(tenant|billium|tariffler)~i', $name), "excluded $name");
            check(! str_starts_with($name, 'axiomasoft/chatom') || in_array($profile, ['chat', 'dev'], true), "excluded $name");
            if (str_starts_with($name, 'axiomasoft/')) {
                $fact = $origins[$name] ?? null;
                check($fact && isset($requirements[$name]) && $p['version'] === $fact['version']
                    && isset($fact['sha1']) && ($p['dist']['shasum'] ?? null) === $fact['sha1']
                    && $p['dist']['reference'] === $fact['commit']
                    && $p['dist']['url'] === "file:///dist/{$fact['sha256']}.zip", "origin $name");
                check(! str_contains($name, 'commerz') || ($profile === 'store'
                    && preg_match('~^axiomasoft/commerz(?:-(catalog|pricing|inventory|shipping|sales))?$~D', $name)), "commerce $name");
            } else {
                check(str_starts_with($p['dist']['url'] ?? '', 'https://'), "invalid dist $name");
            }
            // Existing mutual requirements in two upstream package families.
            $back = match ($name) {
                'league/flysystem-local' => 'league/flysystem',
                'filament/forms', 'filament/infolists',
                'filament/schemas', 'filament/notifications' => 'filament/actions',
                default => null,
            };
            $edges[$name] = array_diff(array_keys($p['require'] ?? []), [$back]);
        }
        $visited = [];
        $visit = static function ($name) use (&$visit, &$visited, $edges) {
            if (! isset($edges[$name]) || ($visited[$name] ?? false)) {
                return;
            }
            check(! isset($visited[$name]), "cycle $name");
            $visited[$name] = false;
            foreach ($edges[$name] as $child) {
                $visit($child);
            }
            $visited[$name] = true;
        };
        foreach (array_keys($edges) as $name) {
            $visit($name);
        }
        foreach (array_intersect_key($requirements, $origins) as $name => $_) {
            check(isset($edges[$name]), "missing $name");
        }
    }
}
