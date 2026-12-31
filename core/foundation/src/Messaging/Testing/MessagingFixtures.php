<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Testing;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Messaging\Contracts\Inbox;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Messaging\Contracts\Outbox;
use Flex\Foundation\Messaging\Contracts\TraceContextBridge;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use Flex\Foundation\Messaging\Internal\NullTraceContextBridge;
use Flex\Foundation\Messaging\Internal\SqlInbox;
use Flex\Foundation\Messaging\Internal\SqlOutbox;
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
        return new SqlOutbox(current: $current, issuer: $issuer, contracts: $contracts, scopes: $scopes, traces: $traces ?? new NullTraceContextBridge);
    }
}
