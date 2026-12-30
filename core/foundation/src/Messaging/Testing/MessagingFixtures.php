<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Testing;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\StoredWorkIssuer;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Messaging\Contracts\Inbox;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Contracts\Outbox;
use FlexCMS\Foundation\Messaging\Contracts\TraceContextBridge;
use FlexCMS\Foundation\Messaging\Data\MessageContract;
use FlexCMS\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use FlexCMS\Foundation\Messaging\Internal\NullTraceContextBridge;
use FlexCMS\Foundation\Messaging\Internal\SqlInbox;
use FlexCMS\Foundation\Messaging\Internal\SqlOutbox;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Psr\Clock\ClockInterface;

/** The same implementations, exposed through contracts for consumer tests. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MessagingFixtures
{
    /** @param list<MessageContract> $contracts */
    public static function contracts(array $contracts): MessageContractRegistry
    {
        return new ArrayMessageContractRegistry(contracts: $contracts);
    }

    public static function inbox(CurrentWorkScope $current, MessageContractRegistry $contracts, ClockInterface $clock): Inbox
    {
        return new SqlInbox(current: $current, contracts: $contracts, clock: $clock);
    }

    public static function outbox(CurrentWorkScope $current, StoredWorkIssuer $issuer, MessageContractRegistry $contracts, ClockInterface $clock, DataScopeCodec $scopes, ?TraceContextBridge $traces = null): Outbox
    {
        return new SqlOutbox(scopes: $scopes, current: $current, issuer: $issuer, contracts: $contracts, clock: $clock, traces: $traces ?? new NullTraceContextBridge);
    }
}
