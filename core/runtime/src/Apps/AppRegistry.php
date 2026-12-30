<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Apps;

use Illuminate\Database\ConnectionInterface;
use Tenant\Enums\IsolationMode;

/**
 * Registry backed by `rt_apps` and `rt_app_module_bindings`.
 */
final readonly class AppRegistry
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    public function findById(string $installationId, string $appId): ?AppDescriptor
    {
        $row = $this->db->table('rt_apps')
            ->where('installation_id', $installationId)
            ->where('app_id', $appId)
            ->first();

        return is_object($row) ? $this->hydrate($row) : null;
    }

    public function findBySlug(string $installationId, string $slug): ?AppDescriptor
    {
        $row = $this->db->table('rt_apps')
            ->where('installation_id', $installationId)
            ->where('slug', $slug)
            ->first();

        return is_object($row) ? $this->hydrate($row) : null;
    }

    /** @return list<AppDescriptor> */
    public function activeForInstallation(string $installationId): array
    {
        $rows = $this->db->table('rt_apps')
            ->where('installation_id', $installationId)
            ->where('is_active', true)
            ->orderBy('slug')
            ->get();

        $apps = [];
        foreach ($rows as $row) {
            $apps[] = $this->hydrate($row);
        }

        AppDescriptor::assertNoWirePrefixCollision(array_map(
            static fn (AppDescriptor $app): string => $app->slug,
            $apps,
        ));

        return $apps;
    }

    private function hydrate(object $row): AppDescriptor
    {
        $appId = is_string($row->app_id ?? null) ? $row->app_id : '';
        $slug = is_string($row->slug ?? null) ? $row->slug : '';
        $title = is_string($row->title ?? null) ? $row->title : '';
        $isolationRaw = is_string($row->isolation_mode ?? null) ? $row->isolation_mode : IsolationMode::Single->value;
        $isActive = (bool) ($row->is_active ?? false);

        /** @var list<string> $modules */
        $modules = [];
        $bindings = $this->db->table('rt_app_module_bindings')
            ->where('app_id', $appId)
            ->where('state', 'enabled')
            ->orderBy('module_id')
            ->pluck('module_id');
        foreach ($bindings as $moduleId) {
            if (is_string($moduleId) && $moduleId !== '') {
                $modules[] = $moduleId;
            }
        }

        return new AppDescriptor(
            appId: $appId,
            slug: $slug,
            title: $title,
            isolationMode: IsolationMode::from($isolationRaw),
            modules: $modules,
            isActive: $isActive,
        );
    }
}
