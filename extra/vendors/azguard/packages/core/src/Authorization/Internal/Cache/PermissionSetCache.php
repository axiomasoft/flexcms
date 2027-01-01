<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Cache;

use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Configuration\Internal\CacheSigningConfig;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Panel;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;
use Throwable;
use UnexpectedValueException;

/**
 * @internal Request/job memo and revision-keyed store of raw authority; never a decision cache.
 *
 * @phpstan-type CompiledContributionIndex array{
 *     super_admin: bool,
 *     exact_grants: array<string, list<Grant>>,
 *     exact_orders: array<string, list<int>>,
 *     wildcard_grants: list<Grant>,
 *     wildcard_orders: list<int>,
 *     role_exact: array<string, true>,
 *     role_wildcards: list<string>,
 *     built_at: DateTimeImmutable,
 *     valid_until: ?DateTimeImmutable,
 *     count: int,
 * }
 */
#[Internal]
final class PermissionSetCache
{
    private const int DEFAULT_SHARED_TTL = 300;

    /** @var array<string, array{items: list<Grant|RoleContribution>, validUntil: DateTimeImmutable}> */
    private array $sets = [];

    /** @var array<string, StateToken> */
    private array $states = [];

    /** @var array<string, string> */
    private array $panels = [];

    /** @var array<string, int> */
    private array $panelCounts = [];

    /** @var array<string, array{index: CompiledContributionIndex, builtAt: DateTimeImmutable, validUntil: ?DateTimeImmutable}> */
    private array $compiledIndexes = [];

    /** @var array<string, string> */
    private array $compiledPanels = [];

    /** @var array<string, int> */
    private array $compiledPanelCounts = [];

    /** @var array<string, string> */
    private array $loggedIgnoredRoles = [];

    private readonly int $maxMemoEntries;

    private readonly int $maxStateEntries;

    private readonly Repository $config;

    public function __construct(private readonly Factory $stores, ?Repository $config = null)
    {
        $this->config = $config ?? app('config');
        $this->maxMemoEntries = AzGuardConfig::cacheMemoLimit($this->config, 'max_memo_entries');
        $this->maxStateEntries = AzGuardConfig::cacheMemoLimit($this->config, 'max_state_entries');
    }

    public function config(): Repository
    {
        return $this->config;
    }

    public function forgetPanel(string $panel): void
    {
        foreach ($this->panels as $key => $id) {
            if ($id === $panel) {
                unset($this->sets[$key], $this->panels[$key]);
            }
        }
        unset($this->panelCounts[$panel]);
        foreach ($this->states as $key => $state) {
            if ($state->panel() === $panel) {
                unset($this->states[$key]);
            }
        }
        foreach ($this->compiledPanels as $key => $id) {
            if ($id === $panel) {
                unset($this->compiledIndexes[$key], $this->compiledPanels[$key]);
            }
        }
        unset($this->compiledPanelCounts[$panel]);
        foreach ($this->loggedIgnoredRoles as $key => $id) {
            if ($id === $panel) {
                unset($this->loggedIgnoredRoles[$key]);
            }
        }
    }

    public function shouldLogIgnoredRole(string $panel, string $source, string $reason, string $role): bool
    {
        $key = IdentityCodec::compose([$panel, $source, $reason, $role]);

        if (isset($this->loggedIgnoredRoles[$key])) {
            return false;
        }

        if (count($this->loggedIgnoredRoles) >= 1024) {
            unset($this->loggedIgnoredRoles[array_key_first($this->loggedIgnoredRoles)]);
        }

        $this->loggedIgnoredRoles[$key] = $panel;

        return true;
    }

    public function hasPanelEntries(string $panel): bool
    {
        return ($this->panelCounts[$panel] ?? 0) > 0;
    }

    public function canHit(Panel $panel, Volatility $volatility, bool $fenced): bool
    {
        if ($volatility === Volatility::Volatile) {
            return false;
        }

        if ($this->hasPanelEntries($panel->id())) {
            return true;
        }

        return $volatility === Volatility::Stable && $fenced && $panel->settings()->cacheStore() !== null;
    }

    public function hasValidSet(string $key, DateTimeImmutable $now): bool
    {
        return isset($this->sets[$key]) && $this->sets[$key]['validUntil'] > $now;
    }

    public function setValidUntil(string $key): ?DateTimeImmutable
    {
        return $this->sets[$key]['validUntil'] ?? null;
    }

    public function hasCompiledIndexes(string $panel): bool
    {
        return ($this->compiledPanelCounts[$panel] ?? 0) > 0;
    }

    /** @return CompiledContributionIndex|null */
    public function compiledIndex(string $key, DateTimeImmutable $now): ?array
    {
        $entry = $this->compiledIndexes[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($now < $entry['builtAt'] || ($entry['validUntil'] !== null && $entry['validUntil'] <= $now)) {
            $panel = $this->compiledPanels[$key] ?? null;
            unset($this->compiledIndexes[$key], $this->compiledPanels[$key]);

            if ($panel !== null) {
                $this->decrementCompiledPanelCount($panel);
            }

            return null;
        }

        unset($this->compiledIndexes[$key]);
        $this->compiledIndexes[$key] = $entry;

        return $entry['index'];
    }

    /** @param CompiledContributionIndex $index */
    public function rememberCompiledIndex(
        string $key,
        array $index,
        string $panel,
        DateTimeImmutable $builtAt,
        ?DateTimeImmutable $validUntil,
    ): void {
        if ($this->maxMemoEntries === 0) {
            return;
        }

        if (isset($this->compiledPanels[$key])) {
            $this->decrementCompiledPanelCount($this->compiledPanels[$key]);
            unset($this->compiledIndexes[$key], $this->compiledPanels[$key]);
        }

        $this->compiledIndexes[$key] = ['index' => $index, 'builtAt' => $builtAt, 'validUntil' => $validUntil];
        $this->compiledPanels[$key] = $panel;
        $this->compiledPanelCounts[$panel] = ($this->compiledPanelCounts[$panel] ?? 0) + 1;

        if (count($this->compiledIndexes) > $this->maxMemoEntries) {
            $oldest = array_key_first($this->compiledIndexes);
            $oldestPanel = $this->compiledPanels[$oldest] ?? null;
            unset($this->compiledIndexes[$oldest], $this->compiledPanels[$oldest]);

            if ($oldestPanel !== null) {
                $this->decrementCompiledPanelCount($oldestPanel);
            }
        }
    }

    private function decrementCompiledPanelCount(string $panel): void
    {
        $remaining = ($this->compiledPanelCounts[$panel] ?? 1) - 1;

        if ($remaining <= 0) {
            unset($this->compiledPanelCounts[$panel]);
        } else {
            $this->compiledPanelCounts[$panel] = $remaining;
        }
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @param  array<string, string>  $saltDimensions
     */
    public static function key(
        StateToken|CodeStateToken $state,
        SubjectRef $subject,
        TenantRef $tenant,
        array $scopes,
        string $source,
        string $readMode,
        string $authority,
        int $generation,
        ?Repository $config = null,
        array $saltDimensions = [],
    ): string {
        if (count($scopes) === 1) {
            $only = $scopes[0];
            $uniqueContexts = [$only->tenant->isGlobal() && $only->context->isGlobal()
                ? '[1,["scope",null,null,null,null]]'
                : IdentityCodec::compose([$only])];
        } else {
            $contexts = [];
            foreach ($scopes as $scope) {
                $contexts[] = IdentityCodec::compose([$scope]);
            }
            sort($contexts, SORT_STRING);
            $uniqueContexts = array_values(array_unique($contexts));
        }
        // ContributionKey (audits/2026-10-09-consistency-design.md, step 4): with the subject's revision the key names
        // what the contributions depend on (incarnation, epoch, revision) and never the panel version, so a write of
        // another subject keeps it. A state without a revision (an opaque source state) keys by its version.
        $revision = match (true) {
            $state instanceof StateToken && $state->subjectRevision() !== null => ['subject', $state->storageId(), $state->panel(), $state->incarnation(),
                $state->epoch(), $state->subjectRevision(), $state->generation(), $state->fingerprint()],
            $state instanceof StateToken => ['storage', $state->storageId(), $state->panel(), $state->incarnation(), $state->version(), $state->epoch(),
                $state->generation(), $state->fingerprint()],
            default => ['code', $state->panel(), $state->buildId(), $state->fingerprint()],
        };

        $saltDigest = $saltDimensions === [] ? '' : self::digestSaltDimensions($saltDimensions);

        return 'azguard:sets:v2:'.IdentityCodec::digest([
            AzGuardConfig::cacheNamespace($config ?? app('config')),
            $revision,
            $generation,
            $subject,
            $tenant,
            $uniqueContexts,
            $source,
            $readMode,
            $authority,
            $saltDigest,
        ]);
    }

    /** @param array<array-key, string> $saltDimensions */
    private static function digestSaltDimensions(array $saltDimensions): string
    {
        if ($saltDimensions === []) {
            return '';
        }

        $normalized = [];
        foreach ($saltDimensions as $dimension => $value) {
            $normalized[(string) $dimension] = $value;
        }
        ksort($normalized, SORT_STRING);

        $encoded = '';
        foreach ($normalized as $dimension => $value) {
            $encoded .= sprintf('%d:%s=%d:%s;', strlen($dimension), $dimension, strlen($value), $value);
        }

        return hash('sha256', $encoded);
    }

    /** @return list<Grant|RoleContribution>|null */
    public function get(string $key, Panel $panel, Volatility $volatility, bool $fenced, DateTimeImmutable $now): ?array
    {
        if ($volatility === Volatility::Volatile) {
            return null;
        }
        $entry = $this->sets[$key] ?? null;

        if ($entry !== null) {
            if ($entry['validUntil'] <= $now) {
                if (isset($this->panels[$key])) {
                    $this->decrementPanelCount($this->panels[$key]);
                }
                unset($this->sets[$key], $this->panels[$key]);

                return null;
            }
            $this->rememberSet($key, $entry, $panel->id());

            return $entry['items'];
        }

        $store = $panel->settings()->cacheStore();

        if ($volatility === Volatility::Stable && $fenced && $store !== null) {
            $signer = SignedEnvelope::fromConfig($this->config);

            if ($signer !== null) {
                $raw = null;

                try {
                    $repository = $this->stores->store($store);
                    $raw = $this->readEnvelope($repository->getStore(), $key);
                    $inspection = $signer->inspect($this->unwrapEnvelope($raw), $key, $now);

                    if ($inspection['status'] === 'future') {
                        return null;
                    }

                    $entry = $inspection['status'] === 'valid'
                        ? $this->decodeWirePayload($inspection['payload'], $inspection['validUntil'], $now)
                        : null;

                    if ($raw !== null && $entry === null) {
                        $this->forgetEnvelope($repository->getStore(), $key, $raw);
                    }
                } catch (Throwable) {
                    // A cache failure is a miss; the authoritative source still decides the outcome.
                    $entry = null;

                    if ($raw !== null) {
                        try {
                            $this->forgetEnvelope($this->stores->store($store)->getStore(), $key, $raw);
                        } catch (Throwable) {
                            // Best effort only.
                        }
                    }
                }
            }
        }

        if ($entry === null || $entry['validUntil'] <= $now) {
            return null;
        }
        $this->rememberSet($key, $entry, $panel->id());

        return $entry['items'];
    }

    /** @param list<Grant|RoleContribution> $items */
    public function put(string $key, Panel $panel, Volatility $volatility, bool $fenced, array $items, DateTimeImmutable $now): void
    {
        if ($volatility === Volatility::Volatile) {
            return;
        }
        $effectiveTtl = min(max(1, $panel->settings()->cacheTtl() ?? self::DEFAULT_SHARED_TTL), SignedEnvelope::MAX_TTL);
        $validUntil = $now->modify('+'.$effectiveTtl.' seconds');
        $active = [];
        foreach ($items as $item) {
            if (! $item->activeAt($now)) {
                continue;
            }
            $active[] = $item;

            if ($item->expiresAt !== null && $item->expiresAt < $validUntil) {
                $validUntil = $item->expiresAt;
            }
        }
        $entry = ['items' => $active, 'validUntil' => $validUntil];
        $this->rememberSet($key, $entry, $panel->id());
        $store = $panel->settings()->cacheStore();

        if ($volatility === Volatility::Stable && $fenced && $store !== null) {
            $signer = SignedEnvelope::fromConfig($this->config);

            if ($signer !== null) {
                $payload = $this->encodeWirePayload($active, $validUntil);
                $envelope = $signer->encode($key, $payload, $now, $validUntil);

                if ($envelope !== null) {
                    try {
                        $repository = $this->stores->store($store);

                        if ($this->supportsStore($repository->getStore())) {
                            $repository->put($key, $envelope, $validUntil);
                        }
                    } catch (Throwable) {
                        // Shared storage is optional; the local entry remains valid.
                    }
                }
            }
        }
    }

    /**
     * Compact versioned JSON wire payload for signed shared cache entries, falling back to PHP serialization
     * only when a custom decision field contains bytes or values JSON cannot represent.
     *
     * @param  list<Grant|RoleContribution>  $items
     */
    private function encodeWirePayload(array $items, DateTimeImmutable $validUntil): string
    {
        $utc = new DateTimeZone('UTC');
        $encoded = [];

        foreach ($items as $item) {
            if ($item instanceof Grant) {
                $row = [
                    'k' => 'g',
                    'p' => $item->pattern->panel(),
                    'l' => $item->pattern->local(),
                    's' => $item->source,
                ];

                if ($item->role !== null) {
                    $row['r'] = $item->role->key();
                }
            } else {
                $row = [
                    'k' => 'r',
                    'p' => $item->role->panel(),
                    'r' => $item->role->key(),
                    's' => $item->source,
                ];
            }

            if ($item->origin !== IdentityCodec::DEFAULT_ORIGIN) {
                $row['o'] = $item->origin;
            }

            if (! $item->scope->tenant->isGlobal()) {
                $row['tt'] = $item->scope->tenant->type();
                $row['ti'] = $item->scope->tenant->id();
            }

            if (! $item->scope->context->isGlobal()) {
                $row['ct'] = $item->scope->context->type();
                $row['ci'] = $item->scope->context->id();
            }

            if ($item->expiresAt !== null) {
                $row['e'] = $item->expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
            }

            $fields = $item->fields();

            if ($fields !== []) {
                $row['f'] = $fields;
            }

            $encoded[] = $row;
        }

        $json = json_encode(
            ['v' => 2, 'validUntil' => $validUntil->format('U.u'), 'items' => $encoded],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return is_string($json) ? $json : serialize(['items' => $items, 'validUntil' => $validUntil]);
    }

    /** @return array{items: list<Grant|RoleContribution>, validUntil: DateTimeImmutable}|null */
    private function decodeWirePayload(string $payload, DateTimeImmutable $expectedValidUntil, DateTimeImmutable $now): ?array
    {
        if ($payload !== '' && $payload[0] === '{') {
            return $this->decodeJsonWirePayload($payload, $expectedValidUntil, $now);
        }

        return $this->decodeLegacyPayload($payload, $expectedValidUntil, $now);
    }

    /** @return array{items: list<Grant|RoleContribution>, validUntil: DateTimeImmutable}|null */
    private function decodeJsonWirePayload(string $payload, DateTimeImmutable $expectedValidUntil, DateTimeImmutable $now): ?array
    {
        $decoded = json_decode($payload, true, 64);

        if (! is_array($decoded) || count($decoded) !== 3 || ($decoded['v'] ?? null) !== 2
            || ($decoded['validUntil'] ?? null) !== $expectedValidUntil->format('U.u')
            || ! isset($decoded['items']) || ! is_array($decoded['items']) || ! array_is_list($decoded['items'])) {
            return null;
        }

        $globalTenant = TenantRef::global();
        $globalContext = AssignmentScopeRef::global();
        $globalScope = AccessScope::in($globalTenant, $globalContext);
        $validUntil = $expectedValidUntil;
        $items = [];

        foreach ($decoded['items'] as $row) {
            if (! is_array($row) || ! is_string($row['k'] ?? null) || ! is_string($row['p'] ?? null) || ! is_string($row['s'] ?? null)) {
                return null;
            }

            $origin = $row['o'] ?? IdentityCodec::DEFAULT_ORIGIN;

            if (! is_string($origin)) {
                return null;
            }

            if (array_key_exists('tt', $row) || array_key_exists('ti', $row)) {
                if (! is_string($row['tt'] ?? null) || ! is_string($row['ti'] ?? null)) {
                    return null;
                }
                $tenant = TenantRef::of($row['tt'], $row['ti']);
            } else {
                $tenant = $globalTenant;
            }

            if (array_key_exists('ct', $row) || array_key_exists('ci', $row)) {
                if (! is_string($row['ct'] ?? null) || ! is_string($row['ci'] ?? null)) {
                    return null;
                }
                $context = AssignmentScopeRef::of($row['ct'], $row['ci']);
            } else {
                $context = $globalContext;
            }

            $scope = ($tenant === $globalTenant && $context === $globalContext) ? $globalScope : AccessScope::in($tenant, $context);

            if (array_key_exists('e', $row)) {
                if (! is_string($row['e'])) {
                    return null;
                }
                $expiresAt = CacheSigningConfig::parseTime($row['e']);

                if ($expiresAt === null) {
                    return null;
                }
            } else {
                $expiresAt = null;
            }

            if (array_key_exists('f', $row)) {
                if (! is_array($row['f'])) {
                    return null;
                }
                $fields = $row['f'];
            } else {
                $fields = [];
            }

            if ($row['k'] === 'g') {
                if (! is_string($row['l'] ?? null)) {
                    return null;
                }

                if (array_key_exists('r', $row)) {
                    if (! is_string($row['r'])) {
                        return null;
                    }
                    $role = RoleKey::of($row['p'], $row['r']);
                } else {
                    $role = null;
                }

                $item = Grant::of(PermissionPattern::of($row['p'], $row['l']), $row['s'], $scope, $role, $origin, $expiresAt, $fields);
            } elseif ($row['k'] === 'r') {
                if (! is_string($row['r'] ?? null)) {
                    return null;
                }

                $item = RoleContribution::of(RoleKey::of($row['p'], $row['r']), $scope, $row['s'], $origin, $expiresAt, $fields);
            } else {
                return null;
            }

            if (! $item->activeAt($now)) {
                continue;
            }

            $items[] = $item;

            if ($item->expiresAt !== null && $item->expiresAt < $validUntil) {
                $validUntil = $item->expiresAt;
            }
        }

        return ['items' => $items, 'validUntil' => $validUntil];
    }

    /** @return array{items: list<Grant|RoleContribution>, validUntil: DateTimeImmutable}|null */
    private function decodeLegacyPayload(string $payload, DateTimeImmutable $expectedValidUntil, DateTimeImmutable $now): ?array
    {
        $stored = $this->decode($payload);

        if ($stored === null || count($stored) !== 2 || ! isset($stored['items'], $stored['validUntil']) || ! is_array($stored['items'])
            || ! array_is_list($stored['items']) || ! $stored['validUntil'] instanceof DateTimeImmutable
            || $stored['validUntil']->format('U.u') !== $expectedValidUntil->format('U.u')) {
            return null;
        }

        $validUntil = $expectedValidUntil;
        $items = [];

        foreach ($stored['items'] as $item) {
            if (! $item instanceof Grant && ! $item instanceof RoleContribution) {
                return null;
            }
            // Keep the factory values: validation alone leaves serialized field references attached.
            $scope = Narrow::instance(IdentityCodec::decode(IdentityCodec::encode($item->scope)), AccessScope::class, 'cached scope');
            $role = $item->role === null ? null : Narrow::instance(IdentityCodec::decode(IdentityCodec::encode($item->role)), RoleKey::class, 'cached role');

            if ($item instanceof Grant) {
                $pattern = Narrow::instance(IdentityCodec::decode(IdentityCodec::encode($item->pattern)), PermissionPattern::class, 'cached pattern');
                $item = Grant::of($pattern, $item->source, $scope, $role, $item->origin, $item->expiresAt, $item->fields());
            } elseif ($role !== null) {
                $item = RoleContribution::of($role, $scope, $item->source, $item->origin, $item->expiresAt, $item->fields());
            } else {
                return null;
            }

            if (! $item->activeAt($now)) {
                continue;
            }

            $items[] = $item;

            if ($item->expiresAt !== null && $item->expiresAt < $validUntil) {
                $validUntil = $item->expiresAt;
            }
        }

        return ['items' => $items, 'validUntil' => $validUntil];
    }

    /** Laravel's generic cache get may deserialize an attacker-controlled object before we can verify the MAC. */
    private function supportsStore(mixed $store): bool
    {
        if ($store instanceof ArrayStore) {
            return true;
        }

        if (! $store instanceof RedisStore) {
            return false;
        }
        $connection = $store->connection();

        return ($connection instanceof PhpRedisConnection && ! $connection->serialized() && ! $connection->compressed())
            || $connection instanceof PredisConnection;
    }

    private function readEnvelope(mixed $store, string $key): mixed
    {
        if (! $this->supportsStore($store)) {
            return null;
        }

        if ($store instanceof ArrayStore) {
            // all(false) reads raw bytes without deserializing them before MAC verification.
            $item = $this->arrayItem($store->all(false)[$key] ?? null);

            if ($item === null) {
                return null;
            }

            if ((float) $item['expiresAt'] !== 0.0 && Carbon::now()->getPreciseTimestamp(3) / 1000 >= $item['expiresAt']) {
                $store->forget($key);

                return null;
            }

            return $item['value'];
        }

        if ($store instanceof RedisStore) {
            $connection = $store->connection();
            $redisKey = $store->getPrefix().$key;
            $maxBytes = SignedEnvelope::MAX_BYTES + 32;
            $script = "if redis.call('STRLEN', KEYS[1]) <= tonumber(ARGV[1]) then return redis.call('GET', KEYS[1]) end redis.call('DEL', KEYS[1]) return false";

            if ($connection::class === PhpRedisConnection::class) {
                $value = $connection->eval($script, 1, $redisKey, $maxBytes);

                return $value === true ? $connection->get($redisKey) : $value;
            }

            if ($connection instanceof PredisConnection) {
                return $connection->command('eval', [$script, 1, $redisKey, $maxBytes]);
            }

            return $connection instanceof PhpRedisConnection ? $connection->get($redisKey) : null;
        }

        return null;
    }

    /** Remove only the rejected bytes, never a concurrent writer's replacement. */
    private function forgetEnvelope(mixed $store, string $key, mixed $raw): void
    {
        if ($store instanceof ArrayStore) {
            if (($this->arrayItem($store->all(false)[$key] ?? null)['value'] ?? null) === $raw) {
                $store->forget($key);
            }
        } elseif ($store instanceof RedisStore && is_string($raw) && $this->supportsStore($store)) {
            $connection = $store->connection();
            $script = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";

            if ($connection instanceof PhpRedisConnection) {
                $connection->eval($script, 1, $store->getPrefix().$key, $raw);
            } elseif ($connection instanceof PredisConnection) {
                $connection->command('eval', [$script, 1, $store->getPrefix().$key, $raw]);
            }
        }
    }

    /** @return array{value: mixed, expiresAt: float|int}|null */
    private function arrayItem(mixed $item): ?array
    {
        // Validate raw storage even when corruption violates ArrayStore's documented entry shape.
        if ($item === null) {
            return null;
        }

        if (! is_array($item) || ! array_key_exists('value', $item) || ! isset($item['expiresAt'])
            || (! is_int($item['expiresAt']) && ! is_float($item['expiresAt']))) {
            throw new UnexpectedValueException('Invalid array cache entry.');
        }

        return ['value' => $item['value'], 'expiresAt' => $item['expiresAt']];
    }

    private function unwrapEnvelope(mixed $raw): mixed
    {
        if ($raw === null || (is_string($raw) && str_starts_with($raw, '{'))) {
            return $raw;
        }

        // Laravel wraps strings with PHP serialization. Parse only that exact primitive, never unserialize it.
        if (! is_string($raw) || strlen($raw) > SignedEnvelope::MAX_BYTES + 32
            || preg_match('/\As:(0|[1-9][0-9]{0,6}):"/', $raw, $match) !== 1) {
            return false;
        }
        $offset = strlen($match[0]);
        $length = (int) $match[1];

        if ($length > SignedEnvelope::MAX_BYTES || strlen($raw) !== $offset + $length + 2
            || ! str_ends_with($raw, '";')) {
            return false;
        }

        return substr($raw, $offset, $length);
    }

    /**
     * The shared store keeps the entry as a string, because Laravel 13 unserializes cached values with
     * `cache.serializable_classes` false by default and would turn every object of an array entry into an
     * incomplete class; only the kernel value objects of a set are allowed back.
     *
     * @return array<mixed>|null
     */
    private function decode(mixed $stored): ?array
    {
        if (! is_string($stored)) {
            return null;
        }
        $entry = @unserialize($stored, ['max_depth' => 64, 'allowed_classes' => [
            Grant::class, RoleContribution::class, PermissionPattern::class, RoleKey::class, AccessScope::class,
            TenantRef::class, AssignmentScopeRef::class, DateTimeImmutable::class,
        ]]);

        return is_array($entry) ? $entry : null;
    }

    public function state(string $key): ?StateToken
    {
        $state = $this->states[$key] ?? null;

        if ($state !== null) {
            unset($this->states[$key]);
            $this->states[$key] = $state;
        }

        return $state;
    }

    public function rememberState(string $key, StateToken $state): void
    {
        if ($this->maxStateEntries === 0) {
            return;
        }
        unset($this->states[$key]);
        $this->states[$key] = $state;

        if (count($this->states) > $this->maxStateEntries) {
            unset($this->states[array_key_first($this->states)]);
        }
    }

    public function forgetState(string $key): void
    {
        unset($this->states[$key]);
    }

    /** @param array{items: list<Grant|RoleContribution>, validUntil: DateTimeImmutable} $entry */
    private function rememberSet(string $key, array $entry, string $panel): void
    {
        if ($this->maxMemoEntries === 0) {
            return;
        }

        if (isset($this->panels[$key])) {
            $this->decrementPanelCount($this->panels[$key]);
            unset($this->sets[$key], $this->panels[$key]);
        }
        $this->sets[$key] = $entry;
        $this->panels[$key] = $panel;
        $this->panelCounts[$panel] = ($this->panelCounts[$panel] ?? 0) + 1;

        if (count($this->sets) > $this->maxMemoEntries) {
            $oldest = array_key_first($this->sets);
            $oldestPanel = $this->panels[$oldest] ?? null;
            unset($this->sets[$oldest], $this->panels[$oldest]);

            if ($oldestPanel !== null) {
                $this->decrementPanelCount($oldestPanel);
            }
        }
    }

    private function decrementPanelCount(string $panel): void
    {
        $remaining = ($this->panelCounts[$panel] ?? 1) - 1;

        if ($remaining <= 0) {
            unset($this->panelCounts[$panel]);
        } else {
            $this->panelCounts[$panel] = $remaining;
        }
    }
}
