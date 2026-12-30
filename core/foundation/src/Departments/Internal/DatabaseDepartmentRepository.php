<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Departments\Internal;

use FlexCMS\Foundation\Departments\Contracts\DepartmentRepository;
use FlexCMS\Foundation\Departments\Data\Department;
use FlexCMS\Foundation\Departments\Events\DepartmentMoved;
use FlexCMS\Foundation\Departments\Exceptions\CrossWorkspaceMoveException;
use FlexCMS\Foundation\Departments\Exceptions\DepartmentCycleException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Override;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * `sys_departments`/`sys_department_user` on ltree.
 *
 * `$connection` mirrors DatabaseSettingsRepository's/DatabaseFeatureFlags'
 * seam (null = app default), used by the PG-only test lane — ltree/GIST
 * have no sqlite equivalent.
 *
 * @internal Department tree persistence.
 */
#[Internal]
final readonly class DatabaseDepartmentRepository implements DepartmentRepository
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Dispatcher $events,
        private ?string $connection = null,
    ) {}

    #[Override]
    public function find(string $id): ?Department
    {
        $row = Models\Department::on($this->connection)->where('id', $id)->first();

        return $row instanceof Models\Department ? $this->toDto($row) : null;
    }

    #[Override]
    public function subtree(string $departmentId): array
    {
        $root = Models\Department::on($this->connection)->where('id', $departmentId)->first();

        if (! $root instanceof Models\Department) {
            return [];
        }

        $query = Models\Department::on($this->connection)
            ->where('workspace_id', $root->workspace_id);
        $query->getQuery()->whereRaw('path <@ ?::ltree', [$root->path])->orderBy('path');
        $rows = $query->get()->all();

        return array_values(array_map($this->toDto(...), $rows));
    }

    #[Override]
    public function primaryOf(string $userId): ?Department
    {
        $departmentId = $this->db()->table('sys_department_user')
            ->where('user_id', $userId)
            ->where('is_primary', true)
            ->value('department_id');

        return is_string($departmentId) ? $this->find($departmentId) : null;
    }

    #[Override]
    public function move(string $departmentId, ?string $newParentId): void
    {
        $this->db()->transaction(function () use ($departmentId, $newParentId): void {
            // (1) Minimal read for the LOCK KEY only. workspace_id is immutable,
            //     so it can be read before the lock; the raw (soft-delete-blind)
            //     query still returns it for a row mid-deletion, so we always
            //     serialize on the right workspace. Absent row → explicit throw,
            //     never a silent no-op.
            $lockWorkspaceId = $this->db()->table('sys_departments')
                ->where('id', $departmentId)
                ->value('workspace_id');

            if (! is_string($lockWorkspaceId)) {
                throw (new ModelNotFoundException)->setModel(Models\Department::class, [$departmentId]);
            }

            // (2) Advisory lock BEFORE reading the mutable path. Xact-scoped,
            //     released on commit — no session-level lock.
            $this->db()->statement('select pg_advisory_xact_lock(hashtext(?))', ['sys_departments:'.$lockWorkspaceId]);

            // (3) RE-READ the moving row UNDER the lock — fresh path/parent_id.
            //     Eloquent (SoftDeletes) excludes a concurrently soft-deleted row,
            //     so firstOrFail() throws instead of running a no-op UPDATE that
            //     matches nothing. All downstream maths use THIS
            //     row, never the pre-lock read.
            /** @var Models\Department $moving */
            $moving = Models\Department::on($this->connection)->where('id', $departmentId)->firstOrFail();

            // The lock key was read before the lock; workspace_id is immutable,
            // but if it changed under us a concurrent writer is doing something
            // the contract forbids — fail loudly rather than lock the wrong key.
            if ($moving->workspace_id !== $lockWorkspaceId) {
                throw new RuntimeException("Department {$departmentId} changed workspace concurrently during move().");
            }

            $newParentPath = '';

            if ($newParentId !== null) {
                /** @var Models\Department $newParent */
                $newParent = Models\Department::on($this->connection)->where('id', $newParentId)->firstOrFail();

                // Parent-side workspace guard, symmetric to the descendant-side
                // filter on the UPDATE below: the new parent
                // is read UNDER the already-held advisory lock and must share the
                // moving row's workspace. ltree paths are globally unique, so a
                // cross-workspace parent slips past the cycle check and the FK
                // layer — reparenting into another tenant's subtree would be a
                // silent cross-tenant integrity breach, not a legal move.
                if ($newParent->workspace_id !== $lockWorkspaceId) {
                    throw new CrossWorkspaceMoveException(departmentId: $departmentId, newParentId: $newParentId);
                }

                if ($newParent->path === $moving->path || str_starts_with($newParent->path, $moving->path.'.')) {
                    throw new DepartmentCycleException(departmentId: $departmentId, newParentId: $newParentId);
                }

                $newParentPath = $newParent->path;
            }

            $oldPath = $moving->path;
            $ownLabel = str_contains($oldPath, '.') ? substr($oldPath, (int) strrpos($oldPath, '.') + 1) : $oldPath;
            $newPath = $newParentPath !== '' ? $newParentPath.'.'.$ownLabel : $ownLabel;

            // ONE UPDATE over the whole subtree (`path <@`) — no recursive
            // per-row traversal: strip the old-parent prefix
            // (nlevel(old moving path) - 1 labels) off every row under the
            // moving path and re-prepend the new parent's path.
            //
            // Scoped to the moving row's workspace: ltree paths are globally
            // unique today, but the contract is per-workspace and
            // subtree()/primaryOf() already filter
            // on workspace_id — a same-shaped path in ANOTHER workspace under
            // `path <@` must never be rewritten by this workspace's move().
            $this->db()->statement(
                'update sys_departments set
                    path = (?::ltree || subpath(path, nlevel(?::ltree) - 1)),
                    parent_id = case when id = ? then ? else parent_id end,
                    updated_at = now()
                where path <@ ?::ltree and workspace_id = ?',
                [$newParentPath, $oldPath, $departmentId, $newParentId, $oldPath, $lockWorkspaceId],
            );

            // Dispatch AFTER the transaction commits, not inside it — the
            // dept_tree cache invalidator (entity-scoped RBAC) must not
            // read uncommitted paths, and a rollback must not leak the event.
            $this->db()->afterCommit(fn () => $this->events->dispatch(
                new DepartmentMoved(departmentId: $departmentId, oldPath: $oldPath, newPath: $newPath),
            ));
        });
    }

    private function toDto(Models\Department $row): Department
    {
        return new Department(
            id: $row->id,
            workspaceId: $row->workspace_id,
            parentId: $row->parent_id,
            path: $row->path,
            name: $row->name,
            headUserId: $row->head_user_id,
            sortOrder: $row->sort_order,
        );
    }

    private function db(): Connection
    {
        /** @var Connection */
        $connection = $this->connections->connection($this->connection);

        return $connection;
    }
}
