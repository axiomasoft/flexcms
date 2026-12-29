<?php

declare(strict_types=1);

namespace AzGuard\Sources\Database\Internal;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Changes\GrantRecord;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Storage\UnsupportedDirectWriteException;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Schema\FieldTarget;
use AzGuard\Storage\Internal\GrantFields;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageReadSession;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use DateTimeImmutable;
use DateTimeZone;
use Packman\Attributes\Internal;
use stdClass;

/**
 * @internal One stored grant row as a `GrantRecord`, the same on the write handle of a mutation and on a read session:
 * a fingerprint read for a form equals the one the writer checks under the lock.
 */
#[Internal]
final class GrantRows
{
    /** @var array<string, GrantFields> */
    private array $fields = [];

    /** @param array<string, class-string<Permission|PermissionGrant|RoleGrant>> $models */
    public function __construct(
        private readonly Storage|StorageReadSession $storage,
        private readonly Panel $panel,
        private readonly PanelRegistry $registry,
        private readonly array $models,
    ) {}

    /** @param 'role'|'permission' $kind */
    public function fields(string $kind): GrantFields
    {
        $target = $kind === 'role' ? FieldTarget::RoleGrant : FieldTarget::PermissionGrant;

        return $this->fields[$kind] ??= GrantFields::for($this->storage, $target, $this->storage->model($target->value, $this->models[$target->value] ?? null)::class,
            $this->panel->fields($target));
    }

    /**
     * The fingerprint covers the build of the panel, the id, the key, the expiry, the fields and the last update.
     *
     * @param  'role'|'permission'  $kind
     */
    public function record(string $kind, stdClass $row): GrantRecord
    {
        $model = $this->model($kind, $row);
        $key = $model instanceof RoleGrant ? $model->roleKey() : $model->permissionKey();
        $pattern = $key instanceof RoleKey ? null : PermissionPattern::of($key->panel(), $key->local());
        $fields = $this->fields($kind)->stored($model);
        $until = $model->expiresAt()?->toDateTimeImmutable();
        $updated = self::utc($row->updated_at ?? null);
        $id = $kind.':'.Narrow::string($row->id ?? null, 'grant id');

        return new GrantRecord(
            id: $id, panel: $model->panel(), scope: AccessScope::in($model->tenantRef(), $model->assignmentScopeRef()),
            subject: $model->subjectRef(), role: $key instanceof RoleKey ? $key : null, permission: $pattern,
            origin: $model->origin(), until: $until, fields: $fields, actor: $model->actorRef(),
            createdAt: self::utc($row->created_at ?? null), updatedAt: $updated,
            fingerprint: IdentityCodec::digest([$this->registry->fingerprint($this->panel->id()), $id, $key->full(),
                $until?->format('Y-m-d H:i:s'), json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $updated?->format('Y-m-d H:i:s')]),
        );
    }

    /**
     * The row as the write-guarded grant model of the panel, bound to its storage.
     *
     * @param  'role'|'permission'  $kind
     */
    public function model(string $kind, stdClass $row): RoleGrant|PermissionGrant
    {
        $target = $kind === 'role' ? 'role_grant' : 'permission_grant';
        $model = $this->storage->model($target, $this->models[$target] ?? null)->newFromBuilder(Narrow::row($row));

        if ((! $model instanceof RoleGrant && ! $model instanceof PermissionGrant) || $model->panel() !== $this->panel->id()) {
            throw new InvalidSourceContributionException('Stored grant identity differs from its query.');
        }

        return $model;
    }

    /**
     * Parses a prefixed grant identifier (`role:<id>` or `permission:<id>`) into its kind and integer row id.
     *
     * @return array{'role'|'permission', int}|null
     */
    public static function parseGrantId(string $id): ?array
    {
        if (preg_match('/\A(role|permission):([1-9][0-9]{0,18})\z/', $id, $parts) !== 1 || (string) (int) $parts[2] !== $parts[2]) {
            return null;
        }

        /** @var 'role'|'permission' $kind */
        $kind = $parts[1];

        return [$kind, (int) $parts[2]];
    }

    /**
     * Extracts the positive integer primary key after the `:` prefix, rejecting malformed or out-of-range ids.
     */
    public static function parseRowId(string $id, string $subject = 'grant'): int
    {
        $colon = strpos($id, ':');
        $numeric = $colon === false ? '' : substr($id, $colon + 1);

        if (preg_match('/\A[1-9][0-9]*\z/', $numeric) !== 1 || (string) (int) $numeric !== $numeric) {
            throw new UnsupportedDirectWriteException("The {$subject} id is outside the integer key range.");
        }

        return (int) $numeric;
    }

    /**
     * Hydrates dynamic permission rows into `PermissionDefinition` values, asserting panel and tenant identity.
     *
     * @param  iterable<array<string, mixed>|object>  $rows
     * @param  class-string<Permission|PermissionGrant|RoleGrant>|null  $modelClass
     * @return list<PermissionDefinition>
     */
    public static function permissionDefinitions(Storage|StorageReadSession $storage, Panel $panel, TenantRef $tenant, iterable $rows, ?string $modelClass = null): array
    {
        $model = null;
        $definitions = [];

        foreach ($rows as $row) {
            $model ??= $storage->model('permission', $modelClass);
            $permission = $model->newFromBuilder(is_array($row) ? $row : Narrow::row($row));

            if (! $permission instanceof Permission || $permission->panel() !== $panel->id() || ! $permission->tenantRef()->equals($tenant)) {
                throw new InvalidSourceContributionException('Dynamic permission identity differs from its query.');
            }

            $definitions[] = new PermissionDefinition(
                local: $permission->permissionKey()->local(),
                authority: PermissionAuthority::Grants,
                label: $permission->displayText('label'),
                group: $permission->displayText('group'),
                description: $permission->displayText('description'),
            );
        }

        return $definitions;
    }

    public static function utc(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }
}
