<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Spaces\Contracts\TenantContext;
use Composer\InstalledVersions;
use Packman\Attributes\Internal;

/** Read-only snapshot of what chatom runs with: packages, plugins, spaces, capabilities, the current tenant and the definitions cache. */
#[Internal]
final readonly class AboutReport
{
    public function __construct(private RuntimeDefinitions $definitions, private DefinitionsLoader $loader, private TenantContext $tenants) {}

    /** @return array{version: string, packages: array<string, string>, plugins: list<string>, disabled: list<string>, spaces: list<string>, capabilities: list<string>, tenant: string|null, cache: array{path: string, cached: bool}, digest: string} */
    public function toArray(): array
    {
        $packages = [];

        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if ($name === 'axiomasoft/chatom' || str_starts_with($name, 'axiomasoft/chatom-')) {
                $packages[$name] = InstalledVersions::getPrettyVersion($name) ?? 'unknown';
            }
        }
        ksort($packages);

        $spaces = array_keys($this->definitions->spaces->all());
        sort($spaces);
        $capabilities = $this->definitions->plugins->capabilityIds();
        sort($capabilities);
        $cachePath = $this->loader->cache()->path();

        return [
            'version' => $packages['axiomasoft/chatom'] ?? 'unknown',
            'packages' => $packages,
            'plugins' => $this->definitions->plugins->order,
            'disabled' => $this->definitions->plugins->disabled,
            'spaces' => $spaces,
            'capabilities' => $capabilities,
            'tenant' => $this->tenants->current()?->value,
            'cache' => ['path' => $cachePath, 'cached' => is_file($cachePath)],
            'digest' => $this->definitions->digest,
        ];
    }

    /** @return array<string, string> the `php artisan about` section */
    public function summary(): array
    {
        $report = $this->toArray();

        return [
            'Version' => $report['version'],
            'Packages' => (string) count($report['packages']),
            'Plugins' => count($report['plugins']).' enabled, '.count($report['disabled']).' disabled',
            'Spaces' => (string) count($report['spaces']),
            'Tenant' => self::tenantLabel($report['tenant']),
            'Definitions cache' => $report['cache']['cached'] ? 'cached' : 'not cached',
        ];
    }

    /**
     * The tenant for a text report: `none` outside a tenant, the key in brackets inside one (as doctor prints it), so a
     * tenant whose key is `none` or `central` never reads like the central context.
     */
    public static function tenantLabel(?string $tenant): string
    {
        return $tenant === null ? 'none' : "[{$tenant}]";
    }
}
