<?php

declare(strict_types=1);

namespace Vaulter\Custody;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Immutable statutory retention profile registry with monotonic extension law:
 * `effective_retain_until = max(current_retain_until, proposed_retain_until)`.
 * Shortening an active retention horizon or clearing an open-ended hold without
 * its statutory release event is strictly forbidden.
 */
#[Internal]
final readonly class RetentionProfileRegistry
{
    public const string STD_5Y = 'STD_5Y';

    public const string INSURANCE_6Y = 'INSURANCE_6Y';

    public const string PDN_CONSENT_3Y = 'PDN_CONSENT_3Y';

    public const string HR_50Y = 'HR_50Y';

    public const string HR_75Y = 'HR_75Y';

    public const string FIXED_ASSET_5Y_POST_EXIT = 'FIXED_ASSET_5Y_POST_EXIT';

    public const string TAX_LOSS_CARRY_15Y = 'TAX_LOSS_CARRY_15Y';

    public const string NK283_LOSS_CARRYFORWARD = 'NK283_LOSS_CARRYFORWARD';

    public const string TAX_AUDIT_ART89_93_HOLD = 'TAX_AUDIT_ART89_93_HOLD';

    public const string LITIGATION_HOLD = 'LITIGATION_HOLD';

    /**
     * @var array<string, array{
     *     code: string,
     *     kind: 'calendar'|'event_driven'|'litigation',
     *     years: int,
     *     open_ended_until_event: bool,
     *     litigation_hold: bool,
     *     alias_of: ?string,
     *     description: string
     * }>
     */
    private const array PROFILES = [
        self::STD_5Y => [
            'code' => self::STD_5Y,
            'kind' => 'calendar',
            'years' => 5,
            'open_ended_until_event' => false,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => 'Standard 5-year statutory primary accounting retention.',
        ],
        self::INSURANCE_6Y => [
            'code' => self::INSURANCE_6Y,
            'kind' => 'calendar',
            'years' => 6,
            'open_ended_until_event' => false,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => '6-year statutory retention for social insurance contribution records.',
        ],
        self::PDN_CONSENT_3Y => [
            'code' => self::PDN_CONSENT_3Y,
            'kind' => 'calendar',
            'years' => 3,
            'open_ended_until_event' => false,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => '3-year statutory retention for personal data consent records.',
        ],
        self::HR_50Y => [
            'code' => self::HR_50Y,
            'kind' => 'calendar',
            'years' => 50,
            'open_ended_until_event' => false,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => '50-year personnel and payroll archive retention (post-2003 records).',
        ],
        self::HR_75Y => [
            'code' => self::HR_75Y,
            'kind' => 'calendar',
            'years' => 75,
            'open_ended_until_event' => false,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => '75-year personnel archive retention (pre-2003 records).',
        ],
        self::FIXED_ASSET_5Y_POST_EXIT => [
            'code' => self::FIXED_ASSET_5Y_POST_EXIT,
            'kind' => 'event_driven',
            'years' => 5,
            'open_ended_until_event' => true,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => 'Open-ended hold until fixed asset disposal/exit plus 5-year tail.',
        ],
        self::TAX_LOSS_CARRY_15Y => [
            'code' => self::TAX_LOSS_CARRY_15Y,
            'kind' => 'event_driven',
            'years' => 5,
            'open_ended_until_event' => true,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => 'Open-ended hold across tax loss carryforward period plus 5-year tail (up to 15 years).',
        ],
        self::NK283_LOSS_CARRYFORWARD => [
            'code' => self::NK283_LOSS_CARRYFORWARD,
            'kind' => 'event_driven',
            'years' => 5,
            'open_ended_until_event' => true,
            'litigation_hold' => false,
            'alias_of' => self::TAX_LOSS_CARRY_15Y,
            'description' => 'Statutory Art. 283 loss carryforward open-ended hold plus 5-year tail.',
        ],
        self::TAX_AUDIT_ART89_93_HOLD => [
            'code' => self::TAX_AUDIT_ART89_93_HOLD,
            'kind' => 'event_driven',
            'years' => 0,
            'open_ended_until_event' => true,
            'litigation_hold' => false,
            'alias_of' => null,
            'description' => 'Open-ended freeze during tax audit or statutory document demand.',
        ],
        self::LITIGATION_HOLD => [
            'code' => self::LITIGATION_HOLD,
            'kind' => 'litigation',
            'years' => 0,
            'open_ended_until_event' => true,
            'litigation_hold' => true,
            'alias_of' => null,
            'description' => 'Indefinite legal/litigation preservation hold until formal release.',
        ],
    ];

    /**
     * @return array<string, array{
     *     code: string,
     *     kind: 'calendar'|'event_driven'|'litigation',
     *     years: int,
     *     open_ended_until_event: bool,
     *     litigation_hold: bool,
     *     alias_of: ?string,
     *     description: string
     * }>
     */
    public static function all(): array
    {
        return self::PROFILES;
    }

    public static function has(string $code): bool
    {
        return isset(self::PROFILES[trim($code)]);
    }

    /**
     * @return array{
     *     code: string,
     *     kind: 'calendar'|'event_driven'|'litigation',
     *     years: int,
     *     open_ended_until_event: bool,
     *     litigation_hold: bool,
     *     alias_of: ?string,
     *     description: string
     * }
     */
    public static function get(string $code): array
    {
        $normalized = trim($code);
        if (!isset(self::PROFILES[$normalized])) {
            throw new InvalidArgumentException("Unknown custody retention profile [$code].");
        }

        return self::PROFILES[$normalized];
    }

    public static function isOpenEnded(string $code): bool
    {
        return self::get($code)['open_ended_until_event'];
    }

    /**
     * Compute `retain_until` in UTC for a profile.
     *
     * Calendar profiles return `$anchorUtc + years`. Event-driven and litigation profiles
     * return `null` (indefinite hold) until a non-null `$releaseEventUtc` occurs, at which
     * point event-driven profiles compute `$releaseEventUtc + tailYears`.
     */
    public static function computeRetainUntil(
        string $profileCode,
        DateTimeImmutable $anchorUtc,
        ?DateTimeImmutable $releaseEventUtc = null,
    ): ?DateTimeImmutable {
        $profile = self::get($profileCode);
        $utc = new DateTimeZone('UTC');

        if ($profile['kind'] === 'calendar') {
            return $anchorUtc->setTimezone($utc)->modify(sprintf('+%d years', $profile['years']));
        }

        if ($profile['kind'] === 'litigation') {
            return null;
        }

        if ($releaseEventUtc === null) {
            return null;
        }

        $released = $releaseEventUtc->setTimezone($utc);

        return $profile['years'] > 0
            ? $released->modify(sprintf('+%d years', $profile['years']))
            : $released;
    }

    /**
     * Enforce the monotonic retention extension invariant:
     * `effective_retain_until = max(current_retain_until, proposed_retain_until)`.
     *
     * Any attempt to shorten an existing `retain_until` or downgrade an open-ended hold
     * is rejected with InvalidArgumentException.
     */
    public static function enforceMonotonicExtension(
        ?DateTimeImmutable $currentRetainUntil,
        ?DateTimeImmutable $proposedRetainUntil,
        bool $currentOpenEnded = false,
        bool $proposedOpenEnded = false,
    ): ?DateTimeImmutable {
        if ($currentOpenEnded && !$proposedOpenEnded) {
            throw new InvalidArgumentException('Cannot downgrade an active open-ended retention hold to a finite horizon.');
        }

        if ($proposedOpenEnded) {
            return null;
        }

        if ($currentRetainUntil === null) {
            return $proposedRetainUntil?->setTimezone(new DateTimeZone('UTC'));
        }

        if ($proposedRetainUntil === null) {
            throw new InvalidArgumentException('Cannot clear an active retention_until horizon.');
        }

        $utc = new DateTimeZone('UTC');
        $currentUtc = $currentRetainUntil->setTimezone($utc);
        $proposedUtc = $proposedRetainUntil->setTimezone($utc);

        if ($proposedUtc < $currentUtc) {
            throw new InvalidArgumentException(sprintf(
                'Monotonic retention violation: proposed retain_until (%s) is earlier than current retain_until (%s).',
                $proposedUtc->format(DateTimeImmutable::ATOM),
                $currentUtc->format(DateTimeImmutable::ATOM),
            ));
        }

        return $proposedUtc > $currentUtc ? $proposedUtc : $currentUtc;
    }

    /**
     * Compute and validate a profile transition from `$currentProfileCode` to `$proposedProfileCode`.
     * Rejects shortening transitions such as `HR_50Y` -> `STD_5Y`.
     */
    public static function enforceMonotonicProfileTransition(
        string $currentProfileCode,
        ?DateTimeImmutable $currentRetainUntil,
        string $proposedProfileCode,
        DateTimeImmutable $anchorUtc,
        ?DateTimeImmutable $releaseEventUtc = null,
    ): ?DateTimeImmutable {
        $currentProfile = self::get($currentProfileCode);
        $proposedProfile = self::get($proposedProfileCode);

        $effectiveCurrent = $currentRetainUntil ?? self::computeRetainUntil($currentProfileCode, $anchorUtc);
        $proposed = self::computeRetainUntil($proposedProfileCode, $anchorUtc, $releaseEventUtc);

        $currentOpenEnded = $currentProfile['open_ended_until_event'] && $currentRetainUntil === null;
        $proposedOpenEnded = $proposedProfile['open_ended_until_event'] && $proposed === null;

        return self::enforceMonotonicExtension(
            $effectiveCurrent,
            $proposed,
            $currentOpenEnded,
            $proposedOpenEnded,
        );
    }
}
