<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Operations;

use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Hierarchy\LtreePathCodec;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Immutable scalar-only verified execution context injected into every `*Action::execute()` and `*Query::execute()`.
 *
 * Boundary fields (app, account, scope, actor, role, slots, epochs) are resolved by the host
 * from verified identity proof and never from untrusted user payloads.
 * Time is never read here: callers pass the current monotonic clock reading explicitly.
 */
final readonly class OperationContext
{
    public const array CHANNELS = ['rest', 'wire', 'mcp', 'in_process', 'cli', 'admin'];

    private const string APP_ID_PATTERN = '/^[a-z][a-z0-9_-]{0,63}$/D';

    private const string CALLER_APP_PATTERN = '/^[a-z][a-z0-9_-]{1,31}$/D';

    private const string SCOPE_MODE_PATTERN = '/^[a-z][a-z_]{0,31}$/D';

    private const string IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:\-]{1,255}$/D';

    private const string TRACEPARENT_PATTERN = '/^00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/D';

    /**
     * Canonically sorted, de-duplicated visible scope identifiers.
     *
     * @var list<string>
     */
    public array $visibleScopeIds;

    /**
     * Canonically sorted, de-duplicated verified `(plan|app|addon|pack):<slug>` slots of the actor.
     *
     * @var list<string>
     */
    public array $licensedAppSlots;

    /**
     * @param  list<string>  $visibleScopeIds
     * @param  list<string>  $licensedAppSlots
     *
     * @throws InvalidArgumentException when any boundary field is malformed (fail closed)
     */
    public function __construct(
        public string $appId,
        public UuidV7 $accountId,
        public ?UuidV7 $activeScopeId,
        public string $scopeMode,
        array $visibleScopeIds,
        public UuidV7 $actorId,
        public ?UuidV7 $activeRoleId,
        public ?string $scopePath,
        array $licensedAppSlots,
        public int $policyEpoch,
        public UuidV7 $operationId,
        public ?string $idempotencyKey,
        public string $traceparent,
        public int $deadline,
        public string $channel,
        public ?string $callerApp = null,
        public ?string $locale = null,
    ) {
        if (preg_match(self::APP_ID_PATTERN, $appId) !== 1) {
            throw new InvalidArgumentException('OperationContext appId must be a canonical lowercase identifier.');
        }

        if (preg_match(self::SCOPE_MODE_PATTERN, $scopeMode) !== 1) {
            throw new InvalidArgumentException('OperationContext scopeMode must be a lowercase snake_case token.');
        }

        $this->visibleScopeIds = self::canonicalList($visibleScopeIds, 'visibleScopeIds');

        if ($activeScopeId !== null && ! in_array($activeScopeId->value, $this->visibleScopeIds, true)) {
            throw new InvalidArgumentException('OperationContext activeScopeId must be one of visibleScopeIds.');
        }

        if ($scopePath !== null) {
            self::assertScopePath($scopePath);
        }

        $slots = self::canonicalList($licensedAppSlots, 'licensedAppSlots');
        foreach ($slots as $slot) {
            if (preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $slot) !== 1) {
                throw new InvalidArgumentException('OperationContext licensedAppSlots must match (plan|app|addon|pack):<slug>.');
            }
        }
        $this->licensedAppSlots = $slots;

        if ($policyEpoch < 0) {
            throw new InvalidArgumentException('OperationContext policyEpoch must be >= 0.');
        }

        if ($idempotencyKey !== null && ! self::isValidIdempotencyKey($idempotencyKey)) {
            throw new InvalidArgumentException('OperationContext idempotencyKey must be 1..255 URL-safe characters.');
        }

        if (preg_match(self::TRACEPARENT_PATTERN, $traceparent) !== 1) {
            throw new InvalidArgumentException('OperationContext traceparent must be a valid W3C version-00 traceparent.');
        }

        if ($deadline <= 0) {
            throw new InvalidArgumentException('OperationContext deadline must be a positive monotonic reading in nanoseconds.');
        }

        if (! in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('OperationContext channel must be one of rest|wire|mcp|in_process|cli|admin.');
        }

        if ($callerApp !== null) {
            if ($callerApp === 'comms' || preg_match(self::CALLER_APP_PATTERN, $callerApp) !== 1) {
                throw new InvalidArgumentException('OperationContext callerApp must be a canonical app slug.');
            }
        }

        if ($channel === 'wire' && $callerApp === null) {
            throw new InvalidArgumentException('OperationContext on the wire channel requires a verified callerApp.');
        }

        if ($locale !== null && $locale === '') {
            throw new InvalidArgumentException('OperationContext locale must be null or a non-empty string.');
        }
    }

    #[\NoDiscard]
    public function hasLicensedAppSlot(string $slot): bool
    {
        return in_array($slot, $this->licensedAppSlots, true);
    }

    public static function isValidIdempotencyKey(string $key): bool
    {
        return preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) === 1;
    }

    /**
     * Remaining deadline budget in whole milliseconds, floored at zero.
     *
     * @throws InvalidArgumentException when the monotonic reading is negative
     */
    #[\NoDiscard]
    public function remainingBudgetMs(int $nowMonotonicNs): int
    {
        self::assertMonotonicReading($nowMonotonicNs);

        $remainingNs = $this->deadline - $nowMonotonicNs;

        return $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
    }

    /**
     * @throws InvalidArgumentException when the monotonic reading is negative
     */
    #[\NoDiscard]
    public function isExpired(int $nowMonotonicNs): bool
    {
        self::assertMonotonicReading($nowMonotonicNs);

        return $nowMonotonicNs >= $this->deadline;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function canonicalList(array $values, string $field): array
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('OperationContext %s must be a list.', $field));
        }

        $strings = [];
        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('OperationContext %s must contain only non-empty strings.', $field));
            }
            $strings[$value] = $value;
        }

        $canonical = array_values($strings);
        sort($canonical, SORT_STRING);

        return $canonical;
    }

    private static function assertMonotonicReading(int $nowMonotonicNs): void
    {
        if ($nowMonotonicNs < 0) {
            throw new InvalidArgumentException('Monotonic clock reading must be >= 0.');
        }
    }

    /**
     * Scope ltree limits match LtreePathCodec (label <= 255, depth <= 64).
     * The byte cap runs first so an unbounded path is rejected before decode explodes it.
     */
    private static function assertScopePath(string $scopePath): void
    {
        $maxBytes = LtreePathCodec::DEFAULT_MAX_DEPTH * LtreePathCodec::MAX_LABEL_LENGTH
            + LtreePathCodec::DEFAULT_MAX_DEPTH - 1;
        if (strlen($scopePath) > $maxBytes) {
            throw new InvalidArgumentException('OperationContext scopePath must be a valid ltree path.');
        }

        try {
            LtreePathCodec::validatePath($scopePath);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('OperationContext scopePath must be a valid ltree path.', 0, $error);
        }
    }
}
