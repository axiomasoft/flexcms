<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Account\Events;

use DateTimeImmutable;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Messaging\Events\DomainEvent;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Fired after {@see FlexCMS\Tenancy\Account\Internal\Lifecycle\AccountLifecycle::startGrace()} has transitioned into
 * `grace` and mirrored `root_account_events`. Built with an
 * explicit {@see TenantContext} — see {@see TrialStarted}'s docblock for
 * why.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class GraceStarted extends DomainEvent
{
    public readonly string $accountId;

    public function __construct(
        AccountRef $account,
        public readonly DateTimeImmutable $graceUntil,
    ) {
        parent::__construct(new TenantContext($account));
        $this->accountId = $account->id;
    }

    #[Override]
    public static function name(): string
    {
        return 'account.grace_started';
    }
}
