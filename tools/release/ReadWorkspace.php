<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use RuntimeException;

/**
 * @return array<int|string, mixed>
 */
function readJson(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("unreadable $path");
    }
    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    check(is_array($data), "invalid json $path");

    return $data;
}

function check(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}

/**
 * @return array<int|string, mixed>
 */
function asArray(mixed $value, string $reason = 'expected array'): array
{
    check(is_array($value), $reason);

    return $value;
}

function asString(mixed $value, string $reason = 'expected string'): string
{
    check(is_string($value), $reason);

    return $value;
}

final readonly class Workspace
{
    /**
     * @param  array<string, array<string, mixed>>  $origins
     * @param  array<string, array<string, string>>  $roots
     */
    public function __construct(public array $origins, public array $roots) {}
}

final class ReadWorkspace
{
    public function read(string $mapPath): Workspace
    {
        $base = dirname($mapPath);
        /** @var array<string, array<string, mixed>> $origins */
        $origins = readJson("$base/origins.json");
        $units = readJson($mapPath);
        $locks = readJson("$base/locks.json");
        $seen = [];
        foreach ($units as $repo => $unit) {
            $repoName = (string) $repo;
            $unitArr = asArray($unit, "source $repoName");
            $url = asString($unitArr['url'] ?? null, "source $repoName");
            $commit = asString($unitArr['commit'] ?? null, "source $repoName");
            check($url === "https://github.com/axiomasoft/$repoName.git"
                || ($repoName === 'flexcms' && $url === 'https://github.com/axiomasoft/corex.git'), "source $repoName");
            check(preg_match('/^[a-f0-9]{40}$/D', $commit) === 1, "source $repoName");
            if (($unitArr['ecosystem'] ?? null) === 'pnpm') {
                check($repoName === 'themeon' && ($unitArr['packages'] ?? null) === ['css' => '@themeply/css'], 'npm origin');

                continue;
            }
            $pins = is_array($unitArr['packagePins'] ?? null) ? $unitArr['packagePins'] : [];
            foreach (asArray($unitArr['packages'] ?? null, "packages $repoName") as $dir => $name) {
                $pkgName = asString($name, "origin $repoName");
                $fact = $origins[$pkgName] ?? null;
                $pin = is_array($pins[$pkgName] ?? null) ? $pins[$pkgName] : [];
                $expectedCommit = $pin['commit'] ?? $commit;
                $expectedVersion = $pin['version'] ?? ($unitArr['version'] ?? null);
                $factPath = is_string($fact['path'] ?? null) ? $fact['path'] : '';
                $validPath = in_array($factPath, [
                    "core/$dir",
                    "packages/$dir",
                    "extra/vendors/$repoName/packages/$dir",
                    "extra/vendors/$repoName/php/$dir",
                ], true);
                check(! isset($seen[$pkgName]) && is_array($fact) && $validPath
                    && preg_match('~^(?:packman|azguard|vaulter|tenant|chatom|commerz|corex)/~', $pkgName) !== 1
                    && ! str_starts_with($pkgName, 'axioma-studio/')
                    && is_string($expectedCommit) && preg_match('/^[a-f0-9]{40}$/D', $expectedCommit) === 1
                    && ($fact['url'] ?? null) === $url && ($fact['commit'] ?? null) === $expectedCommit
                    && ($fact['version'] ?? null) === $expectedVersion && ($fact['license'] ?? null) === 'MIT'
                    && $expectedVersion !== '0.0.0', "origin $pkgName");
                $seen[$pkgName] = true;
            }
        }
        check(array_diff_key($origins, $seen) === [], 'incomplete workspace');
        $repoSha = file_get_contents("$base/repository.sha256");
        check(is_string($repoSha) && hash_file('sha256', '/dist/packages.json') === trim($repoSha), 'repository drift');
        check($origins === readJson('/dist/origins.json'), 'origin drift');
        $withdrawn = is_file('/dist/withdrawn.json') ? readJson('/dist/withdrawn.json') : [];
        $roots = [];
        $baseline = [];
        foreach (['cms', 'store', 'store-enterprise', 'agency'] as $profile) {
            $root = readJson("$base/../../editions/$profile/composer.json");
            $extra = is_array($root['extra'] ?? null) ? $root['extra'] : [];
            $laravel = is_array($extra['laravel'] ?? null) ? $extra['laravel'] : [];
            $config = is_array($root['config'] ?? null) ? $root['config'] : [];
            check(($root['repositories'] ?? null) === [['type' => 'composer', 'url' => 'file:///dist', 'only' => ['flexcms/*', 'axiomasoft/*']]]
                && ($laravel['dont-discover'] ?? null) === ['*']
                && ! isset($root['scripts']) && ($config['allow-plugins'] ?? null) === false, "root $profile");
            /** @var array<string, string> $require */
            $require = asArray($root['require'] ?? null, "require $profile");
            foreach ($require as $name => $constraint) {
                if (preg_match('~^(?:flexcms|axiomasoft)/~', $name) === 1) {
                    check(isset($origins[$name]) && $constraint === ($origins[$name]['version'] ?? null), "constraint $name");
                    $digest = asString($origins[$name]['sha256'] ?? null, "dist $name");
                    check(! in_array($digest, $withdrawn, true), "withdrawn $name");
                    check(hash_file('sha256', "/dist/$digest.zip") === $digest, "dist $name");
                    check(hash_file('sha1', "/dist/$digest.zip") === ($origins[$name]['sha1'] ?? null), "dist shasum $name");
                }
            }
            $roots[$profile] = $require;
            $lock = "$base/../../editions/$profile/composer.lock";
            check(is_file($lock) && hash_file('sha256', $lock) === ($locks[$profile] ?? null), "unknown lock $profile");
            $data = readJson($lock);
            $dataPackages = asArray($data['packages'] ?? null, "lock packages $profile");
            $dataPackagesDev = asArray($data['packages-dev'] ?? null, "lock packages-dev $profile");
            self::validate($profile, [...$dataPackages, ...$dataPackagesDev], $origins, $require);
            $resolved = array_column($dataPackages, null, 'name');
            if ($profile === 'cms') {
                $baseline = $resolved;
            } else {
                $extraPkgs = match ($profile) {
                    'agency' => ['symfony/yaml'],
                    'store' => [
                        'axiomasoft/commerz-catalog', 'axiomasoft/commerz', 'axiomasoft/commerz-inventory',
                        'axiomasoft/commerz-pricing', 'axiomasoft/commerz-sales', 'axiomasoft/commerz-shipping',
                    ],
                    'store-enterprise' => [
                        'axiomasoft/commerz-b2b', 'axiomasoft/commerz-catalog', 'axiomasoft/commerz', 'axiomasoft/commerz-inventory',
                        'axiomasoft/commerz-pricing', 'axiomasoft/commerz-promotions', 'axiomasoft/commerz-sales', 'axiomasoft/commerz-shipping',
                        'axiomasoft/commerz-stored-value', 'axiomasoft/commerz-subscriptions',
                    ],
                };
                check(array_keys(array_diff_key($resolved, $baseline)) === $extraPkgs, "delta $profile");
                foreach ($baseline as $name => $package) {
                    check(($resolved[$name] ?? null) === $package, "shared package $name");
                }
            }
        }
        foreach (['store', 'store-enterprise', 'agency'] as $derived) {
            check(array_diff_assoc($roots['cms'], $roots[$derived]) === [], "shared constraints $derived");
        }

        return new Workspace($origins, $roots);
    }

    /**
     * @param  array<int|string, mixed>  $packages
     * @param  array<string, array<string, mixed>>  $origins
     * @param  array<string, string>  $requirements
     */
    public static function validate(string $profile, array $packages, array $origins, array $requirements): void
    {
        $edges = [];
        foreach ($packages as $p) {
            $pkg = asArray($p, 'invalid package');
            $name = asString($pkg['name'] ?? null, 'invalid package');
            $dist = is_array($pkg['dist'] ?? null) ? $pkg['dist'] : [];
            $source = is_array($pkg['source'] ?? null) ? $pkg['source'] : [];
            $version = asString($pkg['version'] ?? null, "invalid package $name");
            $type = is_string($pkg['type'] ?? null) ? $pkg['type'] : '';
            check(! isset($edges[$name]) && ($dist['type'] ?? '') === 'zip'
                && ($source['type'] ?? null) !== 'path'
                && ! in_array($type, ['composer-plugin', 'composer-installer'], true)
                && preg_match('/^v?0\.0\.0(?:$|[-+])|dev/i', $version) !== 1, "invalid package $name");
            check(preg_match('~flex-?crm|^products/|^flexcms/tenancy$|^axiomasoft/tenant-(?:laravel|panels|postgres)$|^billium/|^tariffler/~i', $name) !== 1, "excluded $name");
            check(! str_starts_with($name, 'axiomasoft/chatom') || in_array($profile, ['chat', 'dev'], true), "excluded $name");
            if (preg_match('~^(?:flexcms|axiomasoft)/~', $name) === 1) {
                $fact = $origins[$name] ?? null;
                $factSha = is_array($fact) ? ($fact['sha256'] ?? null) : null;
                check(is_array($fact) && isset($requirements[$name]) && $version === ($fact['version'] ?? null)
                    && isset($fact['sha1']) && ($dist['shasum'] ?? null) === $fact['sha1']
                    && ($dist['reference'] ?? null) === ($fact['commit'] ?? null)
                    && is_string($factSha) && ($dist['url'] ?? null) === "file:///dist/{$factSha}.zip", "origin $name");
                $allowedCommerz = match ($profile) {
                    'store' => preg_match('~^axiomasoft/commerz(?:-(?:catalog|pricing|inventory|shipping|sales))?$~D', $name) === 1,
                    'store-enterprise' => preg_match('~^axiomasoft/commerz(?:-(?:catalog|pricing|inventory|shipping|sales|b2b|promotions|stored-value|subscriptions))?$~D', $name) === 1,
                    default => false,
                };
                check(! str_contains($name, 'commerz') || $allowedCommerz, "commerce $name");
            } else {
                $distUrl = is_string($dist['url'] ?? null) ? $dist['url'] : '';
                check(str_starts_with($distUrl, 'https://'), "invalid dist $name");
            }
            // Existing mutual requirements in two upstream package families.
            $back = match ($name) {
                'league/flysystem-local' => 'league/flysystem',
                'filament/forms', 'filament/infolists',
                'filament/schemas', 'filament/notifications' => 'filament/actions',
                default => null,
            };
            $pkgRequire = is_array($pkg['require'] ?? null) ? $pkg['require'] : [];
            $edges[$name] = array_diff(array_map('strval', array_keys($pkgRequire)), [$back]);
        }
        $visited = [];
        $visit = static function (string $name) use (&$visit, &$visited, $edges): void {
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
