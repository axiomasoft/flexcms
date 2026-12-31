<?php

declare(strict_types=1);

namespace Flex\Foundation\Settings;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use Flex\Foundation\Settings\Exceptions\SettingValueTooLargeException;
use Flex\Foundation\Settings\Exceptions\SettingVersionConflictException;
use Flex\Sdk\Settings\CmsSettingsHierarchy;
use Flex\Sdk\Settings\SettingsScopeHierarchy;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Hardened cascade settings store (ADR-006, K03):
 * - Canonical root level is `global` (supports CMS & CRM hierarchies and non-UUID `scope_key`).
 * - `COALESCE(scope_key, '')` in `sys_settings_key_uq` and `ON CONFLICT`.
 * - Authoritative `is_secret` / `public_safe` / `x-flex-levels` / `envLocked` from SettingsSchemaRegistry.
 * - Prevents downgrading `is_secret` across cascade layers.
 * - Encrypts secrets with XChaCha20-Poly1305 `$enc` envelope + AAD (with key rotation).
 * - Applies `forGuest` strictly AFTER resolving the most specific effective row (zero fallback leak!).
 * - Measures 64 KB autoload budget across the MERGED effective payload under `pg_advisory_xact_lock`.
 * - Supports `forget()` and `expectedVersion` optimistic locking.
 */
final readonly class CascadeSettingsStore
{
    public const int AUTOLOAD_MAX_BYTES = 65536;

    public const string ZERO_UUID = '00000000-0000-0000-0000-000000000000';

    private const string SCOPE_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\z/D';

    private SettingsScopeHierarchy $hierarchy;

    public function __construct(
        private Connection|ConnectionResolverInterface $connection,
        private int $autoloadMaxBytes = self::AUTOLOAD_MAX_BYTES,
        private ?SettingsSchemaRegistry $schemas = null,
        private ?SettingsSecretCipher $cipher = null,
        ?SettingsScopeHierarchy $hierarchy = null,
        private ?string $connectionName = null,
    ) {
        $this->hierarchy = $hierarchy ?? new CmsSettingsHierarchy;
    }

    private function db(): Connection
    {
        if ($this->connection instanceof Connection) {
            return $this->connection;
        }

        $resolved = $this->connection->connection($this->connectionName);
        if (! $resolved instanceof Connection) {
            throw new RuntimeException('CascadeSettingsStore requires an Illuminate\\Database\\Connection instance.');
        }

        return $resolved;
    }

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
        ?string $scopeKey = null,
        ?int $expectedVersion = null,
    ): void {
        if ($scopeId === '') {
            $scopeId = null;
        }
        if ($scopeKey === '') {
            $scopeKey = null;
        }

        $this->validateScopeTarget($scopeType, $tenantId, $scopeId, $scopeKey);

        if ($this->schemas instanceof SettingsSchemaRegistry) {
            $resolved = $this->schemas->resolveFlags(
                scopeType: $scopeType,
                namespace: $namespace,
                settingKey: $settingKey,
                requestedSecret: $isSecret,
                requestedPublicSafe: $publicSafe,
                requestedAutoload: $autoload,
            );
            $isSecret = $resolved->isSecret;
            $publicSafe = $resolved->publicSafe;
            $autoload = $resolved->autoload;
        }

        if ($isSecret && $publicSafe) {
            throw new InvalidArgumentException('A setting cannot be both is_secret and public_safe.');
        }
        if ($isSecret && $autoload) {
            throw new InvalidArgumentException('A setting cannot be both is_secret and autoload.');
        }

        // Prevent downgrading is_secret compared to any existing row for (namespace, setting_key).
        if (! $isSecret && $this->hasExistingSecretRow($namespace, $settingKey, $tenantId)) {
            throw new SettingSecretDowngradeException($namespace, $settingKey);
        }

        $storedValue = $value;
        if ($isSecret && $this->cipher instanceof SettingsSecretCipher) {
            $aad = SettingsSecretCipher::buildAad($tenantId, $scopeType, $scopeId, $scopeKey, $namespace, $settingKey);
            $storedValue = $this->cipher->encrypt($value, $aad);
        }

        $encoded = json_encode($storedValue, JSON_THROW_ON_ERROR);
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u+00');

        $execute = function () use (
            $scopeType,
            $tenantId,
            $scopeId,
            $scopeKey,
            $namespace,
            $settingKey,
            $encoded,
            $isSecret,
            $publicSafe,
            $autoload,
            $expectedVersion,
            $now,
        ): void {
            if ($autoload) {
                $lockKey = 'sys_settings:autoload:'.($tenantId ?? 'global');
                $this->db()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lockKey]);
                $mergedBytes = $this->mergedAutoloadBytesWithCandidate(
                    $tenantId,
                    $namespace,
                    $settingKey,
                    $encoded,
                );
                if ($mergedBytes > $this->autoloadMaxBytes) {
                    throw new SettingValueTooLargeException($namespace, $settingKey, $mergedBytes, $this->autoloadMaxBytes);
                }
            }

            if ($expectedVersion !== null) {
                $existing = $this->findRow($scopeType, $tenantId, $scopeId, $scopeKey, $namespace, $settingKey, lockForUpdate: true);
                $actualVersion = is_object($existing) && is_numeric($existing->version ?? null)
                    ? (int) $existing->version
                    : null;

                if ($actualVersion !== $expectedVersion) {
                    throw new SettingVersionConflictException($namespace, $settingKey, $expectedVersion, $actualVersion);
                }

                $affected = $this->db()->affectingStatement(
                    <<<'SQL'
                    INSERT INTO sys_settings (
                        id, tenant_id, scope_type, scope_id, scope_key, namespace, setting_key,
                        value_json, is_secret, public_safe, autoload, version, updated_at
                    ) VALUES (
                        ?, ?::uuid, ?, ?::uuid, ?, ?, ?,
                        ?::jsonb, ?, ?, ?, 1, ?
                    )
                    ON CONFLICT (
                        COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                        scope_type,
                        COALESCE(scope_id::text, ''),
                        COALESCE(scope_key, ''),
                        namespace,
                        setting_key
                    ) DO UPDATE SET
                        value_json = EXCLUDED.value_json,
                        is_secret = EXCLUDED.is_secret,
                        public_safe = EXCLUDED.public_safe,
                        autoload = EXCLUDED.autoload,
                        version = sys_settings.version + 1,
                        updated_at = EXCLUDED.updated_at
                    WHERE sys_settings.version = ?
                    SQL,
                    [
                        (string) Str::uuid7(),
                        $tenantId,
                        $scopeType,
                        $scopeId,
                        $scopeKey,
                        $namespace,
                        $settingKey,
                        $encoded,
                        $isSecret ? 'true' : 'false',
                        $publicSafe ? 'true' : 'false',
                        $autoload ? 'true' : 'false',
                        $now,
                        $expectedVersion,
                    ],
                );

                if ($affected !== 1) {
                    $after = $this->findRow($scopeType, $tenantId, $scopeId, $scopeKey, $namespace, $settingKey);
                    $actualAfter = is_object($after) && is_numeric($after->version ?? null)
                        ? (int) $after->version
                        : null;

                    throw new SettingVersionConflictException($namespace, $settingKey, $expectedVersion, $actualAfter);
                }

                return;
            }

            $this->db()->statement(
                <<<'SQL'
                INSERT INTO sys_settings (
                    id, tenant_id, scope_type, scope_id, scope_key, namespace, setting_key,
                    value_json, is_secret, public_safe, autoload, version, updated_at
                ) VALUES (
                    ?, ?::uuid, ?, ?::uuid, ?, ?, ?,
                    ?::jsonb, ?, ?, ?, 1, ?
                )
                ON CONFLICT (
                    COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                    scope_type,
                    COALESCE(scope_id::text, ''),
                    COALESCE(scope_key, ''),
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
                    $scopeKey,
                    $namespace,
                    $settingKey,
                    $encoded,
                    $isSecret ? 'true' : 'false',
                    $publicSafe ? 'true' : 'false',
                    $autoload ? 'true' : 'false',
                    $now,
                ],
            );
        };

        if ($autoload || $expectedVersion !== null) {
            $this->db()->transaction(static function () use ($execute): void {
                $execute();
            });

            return;
        }

        $execute();
    }

    /**
     * Deletes a setting override at the specified scope level.
     */
    public function forget(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        string $namespace,
        string $settingKey,
        ?string $scopeKey = null,
        ?int $expectedVersion = null,
    ): bool {
        if ($scopeId === '') {
            $scopeId = null;
        }
        if ($scopeKey === '') {
            $scopeKey = null;
        }

        $this->validateScopeTarget($scopeType, $tenantId, $scopeId, $scopeKey);

        if ($expectedVersion !== null) {
            $deleted = false;
            $this->db()->transaction(function () use (
                $scopeType,
                $tenantId,
                $scopeId,
                $scopeKey,
                $namespace,
                $settingKey,
                $expectedVersion,
                &$deleted,
            ): void {
                $existing = $this->findRow($scopeType, $tenantId, $scopeId, $scopeKey, $namespace, $settingKey, lockForUpdate: true);
                $actualVersion = is_object($existing) && is_numeric($existing->version ?? null)
                    ? (int) $existing->version
                    : null;
                if ($actualVersion !== $expectedVersion) {
                    throw new SettingVersionConflictException($namespace, $settingKey, $expectedVersion, $actualVersion);
                }

                $affected = $this->scopedQuery($scopeType, $tenantId, $scopeId, $scopeKey)
                    ->where('namespace', $namespace)
                    ->where('setting_key', $settingKey)
                    ->where('version', $expectedVersion)
                    ->delete();

                if ($affected === 0) {
                    $after = $this->findRow($scopeType, $tenantId, $scopeId, $scopeKey, $namespace, $settingKey);
                    $actualAfter = is_object($after) && is_numeric($after->version ?? null)
                        ? (int) $after->version
                        : null;

                    throw new SettingVersionConflictException($namespace, $settingKey, $expectedVersion, $actualAfter);
                }

                $deleted = true;
            });

            return $deleted;
        }

        $query = $this->scopedQuery($scopeType, $tenantId, $scopeId, $scopeKey)
            ->where('namespace', $namespace)
            ->where('setting_key', $settingKey);

        return $query->delete() > 0;
    }

    /**
     * Resolves a single setting via cascade (most specific first -> global).
     *
     * CRITICAL (ADR-006): `forGuest` is applied strictly AFTER resolving the most
     * specific effective row so a non-public/secret override NEVER falls back to `global`.
     *
     * @param  array<array-key, array{0: string, 1: ?string, 2: ?string, 3?: ?string}>|null  $scopeChain
     */
    public function get(
        string $namespace,
        string $settingKey,
        ?string $tenantId = null,
        ?string $scopeId = null,
        bool $forGuest = false,
        ?string $scopeKey = null,
        ?array $scopeChain = null,
    ): mixed {
        $levels = array_values($scopeChain ?? $this->defaultChain($tenantId, $scopeId, $scopeKey));
        if ($levels === []) {
            return null;
        }

        /** @var array<string, int> $levelRank */
        $levelRank = [];
        foreach ($levels as $index => $entry) {
            $levelRank[self::scopeTupleKey($entry[0], $entry[1], $entry[2], $entry[3] ?? null)] = $index;
        }

        $rows = $this->db()->table('sys_settings')
            ->where('namespace', $namespace)
            ->where('setting_key', $settingKey)
            ->where(function (Builder $q) use ($levels): void {
                foreach ($levels as $entry) {
                    $q->orWhere(function (Builder $arm) use ($entry): void {
                        $this->applyScopeFilter($arm, $entry[0], $entry[1], $entry[2], $entry[3] ?? null);
                    });
                }
            })
            ->get(['scope_type', 'tenant_id', 'scope_id', 'scope_key', 'value_json', 'is_secret', 'public_safe']);

        $best = null;
        $bestRank = -1;
        foreach ($rows as $row) {
            if (! is_string($row->scope_type ?? null) || ! is_string($row->value_json ?? null)) {
                continue;
            }
            $rowTenant = is_string($row->tenant_id ?? null) ? $row->tenant_id : null;
            $rowScope = is_string($row->scope_id ?? null) ? $row->scope_id : null;
            $rowScopeKey = is_string($row->scope_key ?? null) ? $row->scope_key : null;
            $rank = $levelRank[self::scopeTupleKey($row->scope_type, $rowTenant, $rowScope, $rowScopeKey)] ?? -1;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $row;
            }
        }

        if ($best === null || ! is_string($best->value_json ?? null)) {
            return null;
        }

        $isSecret = (bool) ($best->is_secret ?? false);
        $publicSafe = (bool) ($best->public_safe ?? false);

        // Apply guest visibility strictly AFTER resolving the effective layer.
        if ($forGuest && ($isSecret || ! $publicSafe)) {
            return null;
        }

        $decoded = json_decode($best->value_json, true, 512, JSON_THROW_ON_ERROR);
        if ($isSecret && SettingsSecretCipher::isEnvelope($decoded)) {
            if (! $this->cipher instanceof SettingsSecretCipher) {
                throw new RuntimeException("SettingsSecretCipher is required to decrypt secret setting [{$namespace}.{$settingKey}].");
            }
            $bestType = is_string($best->scope_type ?? null) ? $best->scope_type : 'global';
            $bestTenant = is_string($best->tenant_id ?? null) ? $best->tenant_id : null;
            $bestScope = is_string($best->scope_id ?? null) ? $best->scope_id : null;
            $bestScopeKey = is_string($best->scope_key ?? null) ? $best->scope_key : null;
            $callerEntry = $levels[$bestRank] ?? [$bestType, $bestTenant, $bestScope, $bestScopeKey];
            $aad = SettingsSecretCipher::buildAad(
                $callerEntry[1],
                $callerEntry[0],
                $callerEntry[2],
                $callerEntry[3] ?? null,
                $namespace,
                $settingKey,
            );

            return $this->cipher->decrypt($decoded, $aad);
        }

        return $decoded;
    }

    /**
     * Returns guest-safe autoloaded settings merged via cascade (filtered AFTER merge).
     *
     * @param  array<array-key, array{0: string, 1: ?string, 2: ?string, 3?: ?string}>|null  $scopeChain
     * @return array<string, mixed>
     */
    public function publicAutoload(?string $tenantId = null, ?string $scopeId = null, ?array $scopeChain = null): array
    {
        return $this->autoload($tenantId, $scopeId, guestOnly: true, scopeChain: $scopeChain);
    }

    /**
     * Returns autoloaded settings merged via cascade (filtered for guests AFTER merge).
     *
     * @param  array<array-key, array{0: string, 1: ?string, 2: ?string, 3?: ?string}>|null  $scopeChain
     * @return array<string, mixed>
     */
    public function autoload(
        ?string $tenantId = null,
        ?string $scopeId = null,
        bool $guestOnly = false,
        ?array $scopeChain = null,
    ): array {
        $levels = array_values($scopeChain ?? $this->defaultChain($tenantId, $scopeId, null));
        if ($levels === []) {
            return [];
        }

        /** @var array<string, int> $levelRank */
        $levelRank = [];
        foreach ($levels as $index => $entry) {
            $levelRank[self::scopeTupleKey($entry[0], $entry[1], $entry[2], $entry[3] ?? null)] = $index;
        }

        $rows = $this->db()->table('sys_settings')
            ->where(function (Builder $q) use ($levels): void {
                foreach ($levels as $entry) {
                    $q->orWhere(function (Builder $arm) use ($entry): void {
                        $this->applyScopeFilter($arm, $entry[0], $entry[1], $entry[2], $entry[3] ?? null);
                    });
                }
            })
            ->selectRaw('scope_type, tenant_id, scope_id, scope_key, namespace, setting_key, autoload, is_secret, public_safe, CASE WHEN autoload THEN value_json ELSE NULL END AS value_json')
            ->orderBy('namespace')
            ->orderBy('setting_key')
            ->get();

        /** @var array<int, list<object>> $buckets */
        $buckets = [];
        foreach ($rows as $row) {
            if (! is_string($row->scope_type ?? null)) {
                continue;
            }
            $rowTenant = is_string($row->tenant_id ?? null) ? $row->tenant_id : null;
            $rowScope = is_string($row->scope_id ?? null) ? $row->scope_id : null;
            $rowScopeKey = is_string($row->scope_key ?? null) ? $row->scope_key : null;
            $rank = $levelRank[self::scopeTupleKey($row->scope_type, $rowTenant, $rowScope, $rowScopeKey)] ?? -1;
            if ($rank >= 0) {
                $buckets[$rank][] = $row;
            }
        }

        /** @var array<string, array{namespace: string, settingKey: string, value: mixed, isSecret: bool, publicSafe: bool}> $effective */
        $effective = [];
        $levelCount = count($levels);
        for ($i = 0; $i < $levelCount; $i++) {
            foreach ($buckets[$i] ?? [] as $row) {
                if (! is_string($row->namespace ?? null) || ! is_string($row->setting_key ?? null)) {
                    continue;
                }
                $key = $row->namespace.'.'.$row->setting_key;
                if (! (bool) ($row->autoload ?? false)) {
                    // Shadow any previously autoloaded key overridden at this layer with autoload = false.
                    unset($effective[$key]);

                    continue;
                }
                if (! is_string($row->value_json ?? null)) {
                    continue;
                }
                $effective[$key] = [
                    'namespace' => $row->namespace,
                    'settingKey' => $row->setting_key,
                    'value' => json_decode($row->value_json, true, 512, JSON_THROW_ON_ERROR),
                    'isSecret' => (bool) ($row->is_secret ?? false),
                    'publicSafe' => (bool) ($row->public_safe ?? false),
                ];
            }
        }

        $result = [];
        foreach ($effective as $key => $meta) {
            if ($guestOnly && ($meta['isSecret'] || ! $meta['publicSafe'])) {
                continue;
            }
            $result[$key] = $meta['value'];
        }

        return $result;
    }

    /**
     * Re-encrypts secret envelopes in `sys_settings` to `$toKid`.
     *
     * @return array{scanned: int, rotated: int}
     */
    public function rotateSecrets(string $toKid, bool $dryRun = false): array
    {
        if (! $this->cipher instanceof SettingsSecretCipher) {
            throw new RuntimeException('SettingsSecretCipher is required to rotate secret settings.');
        }

        $rows = $this->db()->table('sys_settings')
            ->where('is_secret', true)
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'scope_type', 'scope_id', 'scope_key', 'namespace', 'setting_key', 'value_json']);

        $scanned = 0;
        $rotated = 0;
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u+00');

        foreach ($rows as $row) {
            if (! is_string($row->id ?? null)
                || ! is_string($row->scope_type ?? null)
                || ! is_string($row->namespace ?? null)
                || ! is_string($row->setting_key ?? null)
                || ! is_string($row->value_json ?? null)) {
                continue;
            }

            $scanned++;
            $decoded = json_decode($row->value_json, true, 512, JSON_THROW_ON_ERROR);
            $tenantId = is_string($row->tenant_id ?? null) ? $row->tenant_id : null;
            $scopeId = is_string($row->scope_id ?? null) ? $row->scope_id : null;
            $scopeKey = is_string($row->scope_key ?? null) ? $row->scope_key : null;
            $aad = SettingsSecretCipher::buildAad($tenantId, $row->scope_type, $scopeId, $scopeKey, $row->namespace, $row->setting_key);

            if (SettingsSecretCipher::isEnvelope($decoded) && $decoded['kid'] === $toKid) {
                continue;
            }

            $newEnvelope = SettingsSecretCipher::isEnvelope($decoded)
                ? $this->cipher->reencrypt($decoded, $aad, $toKid)
                : $this->cipher->encrypt($decoded, $aad, $toKid);

            $rotated++;
            if (! $dryRun) {
                $this->db()->statement(
                    'UPDATE sys_settings SET value_json = ?::jsonb, version = version + 1, updated_at = ? WHERE id = ?::uuid',
                    [json_encode($newEnvelope, JSON_THROW_ON_ERROR), $now, $row->id],
                );
            }
        }

        return ['scanned' => $scanned, 'rotated' => $rotated];
    }

    public function hierarchy(): SettingsScopeHierarchy
    {
        return $this->hierarchy;
    }

    private function validateScopeTarget(string $scopeType, ?string $tenantId, ?string $scopeId, ?string $scopeKey): void
    {
        if ($scopeType === 'global') {
            if ($tenantId !== null || $scopeId !== null || $scopeKey !== null) {
                throw new InvalidArgumentException('Global setting requires null tenant_id, scope_id, and scope_key.');
            }

            return;
        }

        if ($scopeType === 'tenant') {
            if ($tenantId === null || $scopeId !== null || $scopeKey !== null) {
                throw new InvalidArgumentException('Tenant setting requires tenant_id and null scope_id/scope_key.');
            }

            return;
        }

        if (preg_match(self::SCOPE_TYPE_PATTERN, $scopeType) !== 1) {
            throw new InvalidArgumentException("Unsupported setting scope_type [{$scopeType}].");
        }

        if ($tenantId === null) {
            throw new InvalidArgumentException("Scoped setting [{$scopeType}] requires tenant_id.");
        }

        $nonNull = ($scopeId !== null ? 1 : 0) + ($scopeKey !== null ? 1 : 0);
        if ($nonNull !== 1) {
            throw new InvalidArgumentException("Scoped setting [{$scopeType}] requires exactly one of scope_id or scope_key.");
        }
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string, 3: ?string}>
     */
    private function defaultChain(?string $tenantId, ?string $scopeId, ?string $scopeKey): array
    {
        $levels = [['global', null, null, null]];
        if ($tenantId !== null) {
            $levels[] = ['tenant', $tenantId, null, null];
            if ($scopeId !== null || $scopeKey !== null) {
                $levels[] = ['site', $tenantId, $scopeId, $scopeKey];
            }
        }

        return $levels;
    }

    private function hasExistingSecretRow(string $namespace, string $settingKey, ?string $tenantId): bool
    {
        $query = $this->db()->table('sys_settings')
            ->where('namespace', $namespace)
            ->where('setting_key', $settingKey)
            ->where('is_secret', true);

        if ($tenantId !== null) {
            $query->where(static function (Builder $q) use ($tenantId): void {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            });
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->exists();
    }

    private function findRow(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey,
        string $namespace,
        string $settingKey,
        bool $lockForUpdate = false,
    ): ?object {
        $query = $this->scopedQuery($scopeType, $tenantId, $scopeId, $scopeKey)
            ->where('namespace', $namespace)
            ->where('setting_key', $settingKey);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $row = $query->first(['value_json', 'is_secret', 'public_safe', 'autoload', 'version']);

        return is_object($row) ? $row : null;
    }

    private function scopedQuery(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey,
    ): Builder {
        $query = $this->db()->table('sys_settings');
        $this->applyScopeFilter($query, $scopeType, $tenantId, $scopeId, $scopeKey);

        return $query;
    }

    private function applyScopeFilter(
        Builder $query,
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey,
    ): void {
        $query->where('scope_type', $scopeType);

        $tenantId === null
            ? $query->whereNull('tenant_id')
            : $query->where('tenant_id', $tenantId);
        $scopeId === null
            ? $query->whereNull('scope_id')
            : $query->where('scope_id', $scopeId);
        $scopeKey === null
            ? $query->whereNull('scope_key')
            : $query->where('scope_key', $scopeKey);
    }

    private static function scopeTupleKey(
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey,
    ): string {
        return implode("\0", [
            $scopeType,
            $tenantId === null ? '~' : '='.strtolower($tenantId),
            $scopeId === null ? '~' : '='.strtolower($scopeId),
            $scopeKey === null ? '~' : '='.$scopeKey,
        ]);
    }

    /**
     * Computes merged autoload octet length across global + tenant scopes using PostgreSQL octet_length.
     */
    private function mergedAutoloadBytesWithCandidate(
        ?string $tenantId,
        string $candidateNamespace,
        string $candidateKey,
        string $candidateEncoded,
    ): int {
        $query = $this->db()->table('sys_settings')
            ->where('autoload', true)
            ->selectRaw('namespace, setting_key, octet_length(value_json::text) AS byte_len');

        if ($tenantId !== null) {
            $query->where(static function (Builder $q) use ($tenantId): void {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            });
        } else {
            $query->whereNull('tenant_id');
        }

        $rows = $query->get();
        /** @var array<string, int> $sizesByKey */
        $sizesByKey = [];
        foreach ($rows as $row) {
            if (! is_string($row->namespace ?? null) || ! is_string($row->setting_key ?? null)) {
                continue;
            }
            $k = $row->namespace.'.'.$row->setting_key;
            $len = is_numeric($row->byte_len ?? null) ? (int) $row->byte_len : 0;
            $sizesByKey[$k] = max($sizesByKey[$k] ?? 0, $len);
        }

        $sizesByKey[$candidateNamespace.'.'.$candidateKey] = strlen($candidateEncoded);

        return array_sum($sizesByKey);
    }
}
