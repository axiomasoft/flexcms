<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use DateTimeImmutable;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\AttemptEvidence;
use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderEffectRef;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Enums\AdmissionKind;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Foundation\Context\ProviderDelivery;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Foundation\Contracts\ReferenceOwners;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderDeliveryTest extends TestCase
{
    private static function ticket(): AdmissionTicket
    {
        $scope = new DataScope('deployment', 'account', null, 'binding', 1, 'instance', str_repeat('a', 64), 'user', 'worker');

        return new AdmissionTicket('ticket', $scope, 1, new OperationKey('send', 1), AdmissionKind::ProviderSend);
    }

    private static function attempt(): ProviderAttempt
    {
        $effect = new ProviderEffectRef('account', 'instance', null, 'test.delivery', 'channel', 'message');

        return new ProviderAttempt($effect, 'job', 'claim', 1, new DateTimeImmutable('+1 minute'), str_repeat('b', 64));
    }

    public function test_lost_lease_is_recorded_as_absent_and_recovered_before_retry(): void
    {
        $ticket = self::ticket();
        $attempt = self::attempt();
        $previous = Container::getInstance();
        try {
            $app = new Application(dirname(__DIR__, 3));
            $references = self::createStub(ReferenceAdmission::class);
            $references->method('reserve')->willReturn($ticket);
            $app->instance(ReferenceAdmission::class, $references);
            $app->instance(ReferenceOwners::class, self::createStub(ReferenceOwners::class));

            $ledger = $this->createMock(ProviderEffectLedger::class);
            $ledger->expects(self::exactly(2))->method('inspect')->willReturn(null, new ProviderEffectStatus(
                $attempt->effect, $ticket, null, 'reserved', 'job', 'claim', $attempt->digest,
            ));
            $ledger->expects(self::once())->method('observe')->with($ticket,
                new ProviderObservation(ProviderObservationKind::Absent, 'owner-send-not-started', 'test.delivery'));
            $recovery = $this->createMock(ProviderEffectRecovery::class);
            $recovery->expects(self::once())->method('recover')->with($attempt->effect)->willReturn(true);
            $delivery = new ProviderDelivery($ledger, $recovery, self::createStub(ScopeAdmission::class));
            self::assertNull($delivery->start($ticket->scope, $attempt, 'tests/producer', static function (string $id): bool {
                self::assertSame('ticket', $id);

                return false;
            }));
        } finally {
            Container::setInstance($previous);
        }
    }

    /** @return iterable<string, array{bool, ProviderObservationKind, ?string}> */
    public static function outcomes(): iterable
    {
        yield 'lease lost' => [false, ProviderObservationKind::Accepted, null];
        yield 'provider unreachable' => [true, ProviderObservationKind::Unknown, 'unknown'];
        yield 'provider accepted' => [true, ProviderObservationKind::Accepted, 'reconciled'];
    }

    #[DataProvider('outcomes')]
    public function test_observe_before_owner_commit_and_settle_only_on_success(bool $commit, ProviderObservationKind $kind, ?string $outcome): void
    {
        $ticket = self::ticket();
        $events = [];
        $observation = new ProviderObservation($kind, 'reference', 'test.delivery');
        $ledger = $this->createMock(ProviderEffectLedger::class);
        $ledger->expects(self::once())->method('observe')->with($ticket, $observation)
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'observe';
            });
        $admission = $this->createMock(ScopeAdmission::class);
        if ($outcome === null) {
            $admission->expects(self::never())->method('settle');
        } else {
            $admission->expects(self::once())->method('settle')->with($ticket, new AttemptEvidence($outcome, 'job'))
                ->willReturnCallback(static function () use (&$events): void {
                    $events[] = 'settle';
                });
        }
        $delivery = new ProviderDelivery($ledger, self::createStub(ProviderEffectRecovery::class), $admission);
        $delivery->finish($ticket, $observation, 'job', static function () use (&$events, $commit): bool {
            $events[] = 'commit';

            return $commit;
        });
        self::assertSame($commit ? ['observe', 'commit', 'settle'] : ['observe', 'commit'], $events);
    }
}
