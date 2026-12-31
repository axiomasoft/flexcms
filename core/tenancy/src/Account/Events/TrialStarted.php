<?php

declare(strict_types=1);

namespace Flex\Tenancy\Account\Events;

use DateTimeImmutable;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Messaging\Events\DomainEvent;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Fired after {@see Flex\Tenancy\Account\Internal\Lifecycle\AccountLifecycle::startTrial()} has transitioned
 * `provisioning → trial` and mirrored `root_account_events`.
 * Built with an explicit {@see TenantContext} (not the container-resolved
 * default `DomainEvent` falls back to) — the FSM mutates `root_accounts`
 * from the CENTRAL scope, no tenancy is initialized at the point this
 * fires.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class TrialStarted extends DomainEvent
{
    public readonly string $accountId;

    public function __construct(
        AccountRef $account,
        public readonly DateTimeImmutable $trialEndsAt,
    ) {
        parent::__construct(new TenantContext($account));
        $this->accountId = $account->id;
    }

    #[Override]
    public static function name(): string
    {
        return 'account.trial_started';
    }
}
