<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings;

use FlexCMS\Foundation\Settings\Exceptions\SettingValueTooLargeException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cascade settings store: global -> tenant -> site (site overrides tenant overrides global).
 * Enforces autoload <= 64 KB (65536 bytes) and NOT (is_secret AND public_safe).
 */
final readonly class CascadeSettingsStore
{
    public const int AUTOLOAD_MAX_BYTES = 65536;

    public const string ZERO_UUID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private Connection $connection,
        private int $autoloadMaxBytes = self::AUTOLOAD_MAX_BYTES,
    ) {}

    public function put(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        string $namespace,
        string $settingKey,
        mixed $value,
        bool $isSecret = false,
        bool $publicSafe = false,
        bool $autoload = false,
    ): void {
        if ($isSecret && $publicSafe) {
            throw new InvalidArgumentException('A setting cannot be both is_secret and public_safe.');
        }

        match ($scopeType) {
            'global' => ($tenantId === null && $scopeId === null)
                ? null
                : throw new InvalidArgumentException('Global setting requires null tenant_id and scope_id.'),
            'tenant' => ($tenantId !== null && $scopeId === null)
                ? null
                : throw new InvalidArgumentException('Tenant setting requires tenant_id and null scope_id.'),
            'site' => ($tenantId !== null && $scopeId !== null)
                ? null
                : throw new InvalidArgumentException('Site setting requires both tenant_id and scope_id.'),
            default => throw new InvalidArgumentException("Unsupported setting scope_type [{$scopeType}]."),
        };

        $encoded = json_encode($value, JSON_THROW_ON_ERROR);

        if ($autoload) {
            $existingBytes = $this->autoloadBytesForScope($scopeType, $tenantId, $scopeId, $namespace, $settingKey);
            $totalBytes = $existingBytes + strlen($encoded);
            if ($totalBytes > $this->autoloadMaxBytes) {
                throw new SettingValueTooLargeException($namespace, $settingKey, $totalBytes, $this->autoloadMaxBytes);
            }
        }

        $now = gmdate('Y-m-d H:i:s.u+00');
        $this->connection->statement(
            <<<'SQL'
            INSERT INTO sys_settings (
                id, tenant_id, scope_type, scope_id, namespace, setting_key,
                value_json, is_secret, public_safe, autoload, version, updated_at
            ) VALUES (
                ?, ?::uuid, ?, ?::uuid, ?, ?,
                ?::jsonb, ?, ?, ?, 1, ?
            )
            ON CONFLICT (
                COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                scope_type,
                COALESCE(scope_id, '00000000-0000-0000-0000-000000000000'::uuid),
                namespace,
                setting_key
            ) DO UPDATE SET
                value_json = EXCLUDED.value_json,
                is_secret = EXCLUDED.is_secret,
                public_safe = EXCLUDED.public_safe,
                autoload = EXCLUDED.autoload,
                version = sys_settings.version + 1,
                updated_at = EXCLUDED.updated_at
            SQL,
            [
                (string) Str::uuid7(),
                $tenantId,
                $scopeType,
                $scopeId,
                $namespace,
                $settingKey,
                $encoded,
                $isSecret ? 'true' : 'false',
                $publicSafe ? 'true' : 'false',
                $autoload ? 'true' : 'false',
                $now,
            ],
        );
    }

    /**
     * Resolves a single setting via cascade: site -> tenant -> global.
     * Guests never see secret settings or non-public_safe settings.
     */
    public function get(
        string $namespace,
        string $settingKey,
        ?string $tenantId = null,
        ?string $scopeId = null,
        bool $forGuest = false,
    ): mixed {
        $levels = [['global', null, null]];
        if ($tenantId !== null) {
            $levels[] = ['tenant', $tenantId, null];
            if ($scopeId !== null) {
                $levels[] = ['site', $tenantId, $scopeId];
            }
        }

        foreach (array_reverse($levels) as [$level, $levelTenant, $levelScope]) {
            $query = $this->connection->table('sys_settings')
                ->where('scope_type', $level)
                ->where('namespace', $namespace)
                ->where('setting_key', $settingKey);

            $levelTenant === null
                ? $query->whereNull('tenant_id')
                : $query->where('tenant_id', $levelTenant);
            $levelScope === null
                ? $query->whereNull('scope_id')
                : $query->where('scope_id', $levelScope);

            if ($forGuest) {
                $query->where('is_secret', false)->where('public_safe', true);
            }

            $row = $query->first(['value_json']);
            if ($row !== null && is_string($row->value_json ?? null)) {
                return json_decode($row->value_json, true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return null;
    }

    /**
     * Returns guest-safe autoloaded settings merged via global -> tenant -> site.
     *
     * @return array<string, mixed>
     */
    public function publicAutoload(?string $tenantId = null, ?string $scopeId = null): array
    {
        return $this->autoload($tenantId, $scopeId, guestOnly: true);
    }

    /**
     * Returns autoloaded settings merged via global -> tenant -> site.
     *
     * @return array<string, mixed>
     */
    public function autoload(?string $tenantId = null, ?string $scopeId = null, bool $guestOnly = false): array
    {
        $levels = [['global', null, null]];
        if ($tenantId !== null) {
            $levels[] = ['tenant', $tenantId, null];
            if ($scopeId !== null) {
                $levels[] = ['site', $tenantId, $scopeId];
            }
        }

        $merged = [];
        foreach ($levels as [$level, $levelTenant, $levelScope]) {
            $query = $this->connection->table('sys_settings')
                ->where('scope_type', $level)
                ->where('autoload', true);

            $levelTenant === null
                ? $query->whereNull('tenant_id')
                : $query->where('tenant_id', $levelTenant);
            $levelScope === null
                ? $query->whereNull('scope_id')
                : $query->where('scope_id', $levelScope);

            if ($guestOnly) {
                $query->where('is_secret', false)->where('public_safe', true);
            }

            $rows = $query->orderBy('namespace')->orderBy('setting_key')
                ->get(['namespace', 'setting_key', 'value_json']);

            foreach ($rows as $row) {
                if (is_string($row->namespace ?? null) && is_string($row->setting_key ?? null) && is_string($row->value_json ?? null)) {
                    $merged[$row->namespace.'.'.$row->setting_key] = json_decode($row->value_json, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        }

        return $merged;
    }

    private function autoloadBytesForScope(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        string $excludeNamespace,
        string $excludeKey,
    ): int {
        $query = $this->connection->table('sys_settings')
            ->where('scope_type', $scopeType)
            ->where('autoload', true);

        $tenantId === null
            ? $query->whereNull('tenant_id')
            : $query->where('tenant_id', $tenantId);
        $scopeId === null
            ? $query->whereNull('scope_id')
            : $query->where('scope_id', $scopeId);

        $rows = $query->get(['namespace', 'setting_key', 'value_json']);
        $bytes = 0;
        foreach ($rows as $row) {
            if (($row->namespace ?? null) === $excludeNamespace && ($row->setting_key ?? null) === $excludeKey) {
                continue;
            }
            if (is_string($row->value_json ?? null)) {
                $bytes += strlen($row->value_json);
            }
        }

        return $bytes;
    }
}
