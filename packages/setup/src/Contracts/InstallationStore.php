<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Contracts;

use Illuminate\Support\Collection;

interface InstallationStore
{
    public function exists(): bool;

    /** @param array<string, mixed> $row */
    public function insert(array $row): void;

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $values
     */
    public function activate(array $where, array $values): int;

    /** @param array<string, mixed> $active */
    public function hasActive(string $installationId, array $active): bool;

    /** @return Collection<int, \stdClass> */
    public function readRows(): Collection;
}
