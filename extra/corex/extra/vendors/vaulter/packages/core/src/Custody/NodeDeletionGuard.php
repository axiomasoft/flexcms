<?php

declare(strict_types=1);

namespace Vaulter\Custody;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Deterministic custody guard enforcing statutory 402-FZ / 125-FZ retention holds.
 *
 * Rejects DELETE/purge, overwriting sealed archive revisions with a new version,
 * superseding a held revision, and restoring an older revision with HTTP 423 Locked
 * (`ERR_LEGAL_HOLD` / `vaulter.custody.retention_locked`) whenever:
 * - `litigation_hold === true`,
 * - an open-ended event-driven profile is active (`retention_until === null` with no release event), or
 * - `retention_until > nowUtc`.
 *
 * Append-only archival signature restamping (`.sig.vN` stored as a separate CAS evidence node)
 * is explicitly permitted without mutating sealed archive bytes.
 */
#[Internal]
final readonly class NodeDeletionGuard
{
    public const int HTTP_STATUS_LOCKED = 423;

    public const string ERROR_CODE = 'ERR_LEGAL_HOLD';

    public const string PROBLEM_CODE = 'vaulter.custody.retention_locked';

    public const string OPERATION_DELETE = 'delete';

    public const string OPERATION_PURGE = 'purge';

    public const string OPERATION_COMMIT_NEW_VERSION = 'commit_new_version';

    public const string OPERATION_SUPERSEDE_REVISION = 'supersede_revision';

    public const string OPERATION_RESTORE_REVISION = 'restore_revision';

    public const string OPERATION_UPDATE_CUSTODY = 'update_custody';

    /**
     * Evaluate whether a custody-controlled node/revision is currently locked.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     * @return array{
     *     locked: bool,
     *     http_status: int,
     *     error_code: ?string,
     *     problem_code: ?string,
     *     reason: ?string,
     *     profile_code: ?string,
     *     retention_until: ?string
     * }
     */
    public function evaluate(array $custodyState, ?DateTimeImmutable $nowUtc = null): array
    {
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);

        $rawProfile = $custodyState['retention_profile'] ?? null;
        $profileCode = $rawProfile !== null && trim($rawProfile) !== ''
            ? trim($rawProfile)
            : null;
        $profile = $profileCode !== null ? RetentionProfileRegistry::get($profileCode) : null;

        $litigationHold = ($custodyState['litigation_hold'] ?? false) || ($profile !== null && $profile['litigation_hold']);
        $eventReleasedAt = self::parseUtc($custodyState['event_released_at'] ?? null);
        $retainUntil = self::parseUtc($custodyState['retention_until'] ?? null);
        $anchorAt = self::parseUtc($custodyState['anchor_at'] ?? null);

        if ($retainUntil === null && $profile !== null) {
            if ($profile['kind'] === 'calendar' && $anchorAt !== null) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt);
            } elseif ($profile['kind'] === 'event_driven' && $eventReleasedAt !== null) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt ?? $eventReleasedAt, $eventReleasedAt);
            }
        }

        $openEnded = ($custodyState['open_ended_until_event'] ?? false)
            || ($profile !== null && $profile['open_ended_until_event'] && ($eventReleasedAt === null || $eventReleasedAt > $now));

        if ($litigationHold) {
            return $this->lockedDecision('litigation_hold_active', $profileCode, $retainUntil);
        }

        if ($openEnded) {
            return $this->lockedDecision('open_ended_event_hold_active', $profileCode, $retainUntil);
        }

        if ($retainUntil !== null && $retainUntil > $now) {
            return $this->lockedDecision('retention_horizon_active', $profileCode, $retainUntil);
        }

        return [
            'locked' => false,
            'http_status' => 200,
            'error_code' => null,
            'problem_code' => null,
            'reason' => null,
            'profile_code' => $profileCode,
            'retention_until' => $retainUntil?->format(DateTimeImmutable::ATOM),
        ];
    }

    /**
     * Assert that deleting or purging the node/revision is permitted.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when a legal hold or retention horizon is active.
     */
    public function assertDeletable(
        array $custodyState,
        ?DateTimeImmutable $nowUtc = null,
        string $operation = self::OPERATION_DELETE,
    ): void {
        $this->assertAllowed($custodyState, $operation, $nowUtc);
    }

    /**
     * Assert that committing or superseding a file revision is permitted.
     *
     * Archival CAdES-A restamping MUST write `.sig.vN` as a brand-new separate CAS evidence
     * node (`$isNewSeparateCasNode = true`, `$appendOnlyEvidence = true`, and `$artifactName`
     * matching `.sig.vN`), never appending a revision to or overwriting an already-held file node.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when mutation is blocked by an active hold.
     */
    public function assertRevisionCommitAllowed(
        array $custodyState,
        ?DateTimeImmutable $nowUtc = null,
        ?string $artifactName = null,
        bool $appendOnlyEvidence = false,
        string $operation = self::OPERATION_COMMIT_NEW_VERSION,
        bool $isNewSeparateCasNode = false,
    ): void {
        if (
            $operation === self::OPERATION_COMMIT_NEW_VERSION
            && $isNewSeparateCasNode
            && $appendOnlyEvidence
            && self::isAppendOnlyEvidenceArtifact($artifactName)
        ) {
            return;
        }

        $this->assertAllowed($custodyState, $operation, $nowUtc);
    }

    /**
     * Assert that restoring a previous file revision onto a node is permitted.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when restore is blocked by an active hold.
     */
    public function assertRevisionRestoreAllowed(array $custodyState, ?DateTimeImmutable $nowUtc = null): void
    {
        $this->assertAllowed($custodyState, self::OPERATION_RESTORE_REVISION, $nowUtc);
    }

    /**
     * Assert that transitioning custody metadata from `$currentState` to `$proposedState`
     * obeys monotonic retention extension (`effective_retain_until = max(current, proposed)`)
     * and hold immutability.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $currentState
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $proposedState
     *
     * @throws HttpException            with HTTP 423 Locked when a transition weakens or removes an active hold/retention.
     * @throws InvalidArgumentException when proposed custody fields contain unknown profiles or invalid dates.
     */
    public function assertCustodyTransitionAllowed(
        array $currentState,
        array $proposedState,
        ?DateTimeImmutable $nowUtc = null,
        bool $eventReleaseConfirmed = false,
    ): void {
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);

        $proposed = $this->resolveNormalizedState($proposedState, $now);
        if ($currentState === []) {
            return;
        }

        $current = $this->resolveNormalizedState($currentState, $now);

        if ($current['litigation_hold'] && !$proposed['litigation_hold']) {
            $this->throwLocked(
                self::OPERATION_UPDATE_CUSTODY,
                'litigation_hold_immutable',
                $current['profile_code'],
                $current['retain_until'],
            );
        }

        if ($proposed['event_released_at'] !== null && $proposed['event_released_at'] > $now) {
            $this->throwLocked(
                self::OPERATION_UPDATE_CUSTODY,
                'future_event_release_forbidden',
                $current['profile_code'] ?? $proposed['profile_code'],
                $current['retain_until'] ?? $proposed['retain_until'],
            );
        }

        $requestedRelease = !$proposed['open_ended']
            || (array_key_exists('open_ended_until_event', $proposedState) && $proposedState['open_ended_until_event'] === false)
            || ($current['event_released_at'] === null && $proposed['event_released_at'] !== null);

        if ($current['open_ended'] && $requestedRelease) {
            // Releasing an open-ended event-driven hold requires explicit confirmation that the
            // release event has already occurred (`event_released_at <= nowUtc`), never a future
            // or unconfirmed timestamp.
            $validEventRelease = $eventReleaseConfirmed
                && !$current['litigation_hold']
                && $current['profile'] !== null
                && $current['profile']['kind'] === 'event_driven'
                && $proposed['profile'] !== null
                && self::isSameOrAliasProfile($current['profile'], $proposed['profile'])
                && $proposed['event_released_at'] !== null
                && $proposed['event_released_at'] <= $now;

            if ($validEventRelease) {
                $expectedTail = RetentionProfileRegistry::computeRetainUntil(
                    $current['profile']['code'],
                    $proposed['anchor_at'] ?? $current['anchor_at'] ?? $proposed['event_released_at'],
                    $proposed['event_released_at'],
                );
                if (
                    $proposed['retain_until'] === null
                    || $expectedTail === null
                    || $proposed['retain_until'] < $expectedTail
                ) {
                    $validEventRelease = false;
                }
            }

            if (!$validEventRelease) {
                $this->throwLocked(
                    self::OPERATION_UPDATE_CUSTODY,
                    'open_ended_hold_immutable',
                    $current['profile_code'],
                    $current['retain_until'],
                );
            }
        }

        if ($current['profile'] !== null) {
            if ($proposed['profile'] === null) {
                if (
                    $current['litigation_hold']
                    || $current['open_ended']
                    || $current['retain_until'] === null
                    || $current['retain_until'] > $now
                ) {
                    $this->throwLocked(
                        self::OPERATION_UPDATE_CUSTODY,
                        'retention_profile_removal_blocked',
                        $current['profile_code'],
                        $current['retain_until'],
                    );
                }
            } else {
                if ($current['profile']['kind'] === 'litigation' && $proposed['profile']['kind'] !== 'litigation') {
                    $this->throwLocked(
                        self::OPERATION_UPDATE_CUSTODY,
                        'litigation_hold_immutable',
                        $current['profile_code'],
                        $current['retain_until'],
                    );
                }

                if (
                    $current['profile']['kind'] === 'calendar'
                    && $proposed['profile']['kind'] === 'calendar'
                    && $proposed['profile']['years'] < $current['profile']['years']
                ) {
                    $this->throwLocked(
                        self::OPERATION_UPDATE_CUSTODY,
                        'retention_profile_downgrade_blocked',
                        $current['profile_code'],
                        $current['retain_until'],
                    );
                }
            }
        }

        // Monotonic retention horizon invariant MUST hold unconditionally whenever a retention_until
        // was already persisted — even when the proposed state activates litigation_hold or open_ended.
        if ($current['retain_until'] !== null) {
            if ($proposed['retain_until'] === null) {
                $this->throwLocked(
                    self::OPERATION_UPDATE_CUSTODY,
                    'retention_until_removal_blocked',
                    $current['profile_code'],
                    $current['retain_until'],
                );
            }

            if ($proposed['retain_until'] < $current['retain_until']) {
                $this->throwLocked(
                    self::OPERATION_UPDATE_CUSTODY,
                    'monotonic_retention_violation',
                    $current['profile_code'],
                    $current['retain_until'],
                );
            }
        }
    }

    /**
     * Validate raw `properties['custody']` entries before persisting them.
     *
     * @param array<string, mixed> $raw
     */
    public static function validateRawCustodyNamespace(array $raw): void
    {
        if (array_key_exists('retention_profile', $raw)) {
            if (!is_string($raw['retention_profile']) || trim($raw['retention_profile']) === '') {
                throw new InvalidArgumentException('Custody retention_profile must be a non-empty registered profile code.');
            }
            RetentionProfileRegistry::get($raw['retention_profile']);
        }

        foreach (['retention_until', 'event_released_at', 'anchor_at'] as $dateKey) {
            if (array_key_exists($dateKey, $raw)) {
                if (!is_string($raw[$dateKey]) || trim($raw[$dateKey]) === '') {
                    throw new InvalidArgumentException("Custody {$dateKey} must be a valid UTC ISO-8601 timestamp.");
                }
                self::parseUtc($raw[$dateKey]);
            }
        }

        foreach (['litigation_hold', 'open_ended_until_event'] as $boolKey) {
            if (array_key_exists($boolKey, $raw)) {
                $parsed = filter_var($raw[$boolKey], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if ($parsed === null) {
                    throw new InvalidArgumentException("Custody {$boolKey} must be a boolean value.");
                }
            }
        }
    }

    /**
     * Check whether an artifact filename represents a valid append-only CAdES-A restamped
     * cryptographic evidence file (`.sig.v1`, `.sig.v2`, ...).
     */
    public static function isAppendOnlyEvidenceArtifact(?string $artifactName): bool
    {
        if ($artifactName === null) {
            return false;
        }

        return preg_match('/\.sig\.v[1-9][0-9]*\z/i', trim($artifactName)) === 1;
    }

    /**
     * Extract normalized custody state from a node's `properties` array.
     *
     * @param array<string, mixed>|null $properties
     * @return array{
     *     retention_profile?: ?string,
     *     retention_until?: ?string,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: ?string,
     *     anchor_at?: ?string
     * }
     */
    public static function extractFromProperties(?array $properties): array
    {
        if ($properties === null || !isset($properties['custody']) || !is_array($properties['custody'])) {
            return [];
        }

        /** @var array<string, mixed> $raw */
        $raw = $properties['custody'];
        $state = [];

        foreach (['retention_profile', 'retention_until', 'event_released_at', 'anchor_at'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                $state[$key] = trim($raw[$key]);
            }
        }
        if (array_key_exists('litigation_hold', $raw)) {
            $state['litigation_hold'] = filter_var($raw['litigation_hold'], FILTER_VALIDATE_BOOL);
        }
        if (array_key_exists('open_ended_until_event', $raw)) {
            $state['open_ended_until_event'] = filter_var($raw['open_ended_until_event'], FILTER_VALIDATE_BOOL);
        }

        return $state;
    }

    /**
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     */
    private function assertAllowed(array $custodyState, string $operation, ?DateTimeImmutable $nowUtc): void
    {
        $decision = $this->evaluate($custodyState, $nowUtc);
        if (!$decision['locked']) {
            return;
        }

        $this->throwLocked(
            $operation,
            $decision['reason'] ?? 'locked',
            $decision['profile_code'],
            $decision['retention_until'] !== null ? self::parseUtc($decision['retention_until']) : null,
        );
    }

    private function throwLocked(
        string $operation,
        string $reason,
        ?string $profileCode,
        ?DateTimeImmutable $retainUntil,
    ): never {
        $profile = $profileCode ?? 'unspecified';
        $until = $retainUntil?->format(DateTimeImmutable::ATOM) ?? 'open-ended';

        throw new HttpException(
            statusCode: self::HTTP_STATUS_LOCKED,
            message: sprintf(
                '%s (%s): operation [%s] blocked by active statutory retention hold [profile=%s, retain_until=%s, reason=%s].',
                self::ERROR_CODE,
                self::PROBLEM_CODE,
                $operation,
                $profile,
                $until,
                $reason,
            ),
            headers: [
                'X-Vaulter-Error-Code' => self::ERROR_CODE,
                'X-Vaulter-Problem-Code' => self::PROBLEM_CODE,
            ],
            code: self::HTTP_STATUS_LOCKED,
        );
    }

    /**
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     * @return array{
     *     profile_code: ?string,
     *     profile: ?array{
     *         code: string,
     *         kind: 'calendar'|'event_driven'|'litigation',
     *         years: int,
     *         open_ended_until_event: bool,
     *         litigation_hold: bool,
     *         alias_of: ?string,
     *         description: string
     *     },
     *     litigation_hold: bool,
     *     open_ended: bool,
     *     retain_until: ?DateTimeImmutable,
     *     event_released_at: ?DateTimeImmutable,
     *     anchor_at: ?DateTimeImmutable
     * }
     */
    private function resolveNormalizedState(array $custodyState, ?DateTimeImmutable $nowUtc = null): array
    {
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);

        $rawProfile = $custodyState['retention_profile'] ?? null;
        $profileCode = $rawProfile !== null && trim($rawProfile) !== ''
            ? trim($rawProfile)
            : null;
        $profile = $profileCode !== null ? RetentionProfileRegistry::get($profileCode) : null;

        $litigationHold = ($custodyState['litigation_hold'] ?? false) || ($profile !== null && $profile['litigation_hold']);
        $eventReleasedAt = self::parseUtc($custodyState['event_released_at'] ?? null);
        $retainUntil = self::parseUtc($custodyState['retention_until'] ?? null);
        $anchorAt = self::parseUtc($custodyState['anchor_at'] ?? null);

        if ($retainUntil === null && $profile !== null) {
            if ($profile['kind'] === 'calendar' && $anchorAt !== null) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt);
            } elseif ($profile['kind'] === 'event_driven' && $eventReleasedAt !== null && $eventReleasedAt <= $now) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt ?? $eventReleasedAt, $eventReleasedAt);
            }
        }

        $openEnded = ($custodyState['open_ended_until_event'] ?? false)
            || ($profile !== null && $profile['open_ended_until_event'] && ($eventReleasedAt === null || $eventReleasedAt > $now));

        return [
            'profile_code' => $profileCode,
            'profile' => $profile,
            'litigation_hold' => $litigationHold,
            'open_ended' => $openEnded,
            'retain_until' => $retainUntil,
            'event_released_at' => $eventReleasedAt,
            'anchor_at' => $anchorAt,
        ];
    }

    /**
     * @param array{code: string, alias_of: ?string} $left
     * @param array{code: string, alias_of: ?string} $right
     */
    private static function isSameOrAliasProfile(array $left, array $right): bool
    {
        $leftCanonical = $left['alias_of'] ?? $left['code'];
        $rightCanonical = $right['alias_of'] ?? $right['code'];

        return $leftCanonical === $rightCanonical;
    }

    /**
     * @return array{
     *     locked: true,
     *     http_status: 423,
     *     error_code: string,
     *     problem_code: string,
     *     reason: string,
     *     profile_code: ?string,
     *     retention_until: ?string
     * }
     */
    private function lockedDecision(string $reason, ?string $profileCode, ?DateTimeImmutable $retainUntil): array
    {
        return [
            'locked' => true,
            'http_status' => self::HTTP_STATUS_LOCKED,
            'error_code' => self::ERROR_CODE,
            'problem_code' => self::PROBLEM_CODE,
            'reason' => $reason,
            'profile_code' => $profileCode,
            'retention_until' => $retainUntil?->format(DateTimeImmutable::ATOM),
        ];
    }

    private static function parseUtc(DateTimeImmutable|string|null $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $utc = new DateTimeZone('UTC');
        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone($utc);
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($trimmed, $utc))->setTimezone($utc);
        } catch (Throwable $e) {
            throw new InvalidArgumentException("Invalid UTC custody timestamp [{$trimmed}].", previous: $e);
        }
    }
}
