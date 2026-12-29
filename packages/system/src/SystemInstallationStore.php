<?php

declare(strict_types=1);

namespace FlexCMS\System;

use FlexCMS\Setup\Contracts\InstallationStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class SystemInstallationStore implements InstallationStore
{
    public function exists(): bool
    {
        return DB::table('sys_installations')->exists();
    }

    /** @param array<string, mixed> $row */
    public function insert(array $row): void
    {
        DB::table('sys_installations')->insert($row);
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $values
     */
    public function activate(array $where, array $values): int
    {
        return DB::table('sys_installations')->where($where)->update($values);
    }

    /** @param array<string, mixed> $active */
    public function hasActive(string $installationId, array $active): bool
    {
        return DB::table('sys_installations')
            ->where('installation_id', $installationId)
            ->where($active)
            ->exists();
    }

    /** @return Collection<int, \stdClass> */
    public function readRows(): Collection
    {
        return DB::table('sys_installations')->useWritePdo()->limit(2)->get();
    }
}
