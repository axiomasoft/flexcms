<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Composer\InstalledVersions;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Exceptions\LifecycleBlocked;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as LaravelApplication;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LifecycleCatalogue
{
    /** @var array<string, array{0: string, 1: string}> */
    private const array PROBE_OWNERS = [
        'flexcms/dam' => ['Flex\\Dam\\MediaServiceProvider', 'flexcms/dam'],
        'flexcms/operations' => ['Flex\\Operations\\OperationsServiceProvider', 'flexcms/operations'],
        'flexcms/panels' => ['Flex\\Panels\\PanelsServiceProvider', 'axiomasoft/packman-panels'],
        'flexcms/notifications' => ['Flex\\Notifications\\NotificationsServiceProvider', 'flexcms/notifications'],
        'flexcms/scheduler' => ['Flex\\Scheduler\\SchedulerServiceProvider', 'flexcms/scheduler'],
        'flexcms/workflow' => ['Flex\\Workflow\\WorkflowServiceProvider', 'flexcms/workflow'],
        'flexcms/custom-fields' => ['Flex\\CustomFields\\CustomFieldsServiceProvider', 'flexcms/custom-fields'],
        'flexcms/import-export' => ['Flex\\ImportExport\\ImportExportServiceProvider', 'flexcms/import-export'],
        'flexcms/intl' => ['Flex\\Intl\\IntlServiceProvider', 'flexcms/intl'],
        'flexcms/search' => ['Flex\\Search\\SearchServiceProvider', 'flexcms/search'],
        'flexcms/tenancy' => ['Flex\\Tenancy\\TenancyServiceProvider', 'flexcms/tenancy'],
        'flexcms/webhooks' => ['Flex\\Webhooks\\WebhooksServiceProvider', 'flexcms/webhooks'],
    ];

    public function __construct(private Application $app) {}

    /** @return non-empty-list<string> */
    public function packages(ModuleRef $first, ModuleRef ...$rest): array
    {
        $packages = [];
        foreach ([$first, ...$rest] as $ref) {
            if (! InstalledVersions::isInstalled($ref->package) && ! isset($this->composition()[$ref->package])) {
                throw new LifecycleBlocked('Uninstalled reference owner '.$ref->package);
            }
            $packages[] = $ref->package;
        }
        $packages = array_values(array_unique($packages));
        sort($packages, SORT_STRING);

        return $packages;
    }

    /** @param array<string,array<string,mixed>> $composition
     * @return list<string>
     */
    public function expectedOwners(array $composition): array
    {
        $owners = ['flexcms/foundation'];
        $loadedProviders = $this->app instanceof LaravelApplication ? $this->app->getLoadedProviders() : null;

        foreach (self::PROBE_OWNERS as $package => [$provider, $owner]) {
            if (! isset($composition[$package])) {
                continue;
            }
            if ($loadedProviders !== null && ! isset($loadedProviders[$provider])) {
                continue;
            }
            $owners[] = $owner;
        }

        if (isset($composition['flex/crm'])) {
            $owners[] = 'flex/crm';
        }

        sort($owners, SORT_STRING);

        return array_values(array_unique($owners));
    }

    /** @return array<string,array<string,mixed>> */
    public function composition(): array
    {
        $path = $this->app->basePath('vendor/composer/installed.json');
        $contents = is_readable($path) ? file_get_contents($path) : false;
        $document = is_string($contents) ? json_decode($contents, true, flags: JSON_THROW_ON_ERROR) : null;

        if (! is_array($document) || ! is_array($document['packages'] ?? null)) {
            throw new LifecycleBlocked('Installed Composer composition unavailable.');
        }
        $map = [];
        foreach ($document['packages'] as $record) {
            if (! is_array($record) || ! is_string($record['name'] ?? null) || ! is_string($record['version'] ?? null)) {
                throw new LifecycleBlocked('Incomplete installed Composer declaration.');
            }
            $map[$record['name']] = LifecycleCheckpoint::map($record);
        }
        ksort($map, SORT_STRING);

        return $map;
    }
}
