<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use FlexCMS\Delivery\Trust\Data\SequenceDecision;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\SequenceGuard;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SequenceGuard::class)]
final class SequenceGuardTest extends TestCase
{
    public function test_handles_initial_advance_replay_conflict_and_regression(): void
    {
        $guard = new SequenceGuard;
        $d1 = str_repeat('a', 64);
        $d2 = str_repeat('b', 64);
        $d3 = str_repeat('c', 64);

        $first = $guard->compare(null, 'receipts', 1, $d1);
        self::assertTrue($first->isAccepted());
        self::assertSame(SequenceDecision::STATUS_NEW, $first->status);
        self::assertSame(1, $first->nextFloor->maxSequence);
        self::assertSame($d1, $first->nextFloor->lastDigest);

        $advance = $guard->compare($first->nextFloor, 'receipts', 5, $d2);
        self::assertTrue($advance->isAccepted());
        self::assertSame(SequenceDecision::STATUS_NEW, $advance->status);
        self::assertSame(5, $advance->nextFloor->maxSequence);
        self::assertSame($d2, $advance->nextFloor->lastDigest);

        $replay = $guard->compare($advance->nextFloor, 'receipts', 5, $d2);
        self::assertTrue($replay->isAccepted());
        self::assertSame(SequenceDecision::STATUS_EXACT_REPLAY, $replay->status);
        self::assertSame($advance->nextFloor, $replay->nextFloor);

        $conflict = $guard->compare($advance->nextFloor, 'receipts', 5, $d3);
        self::assertFalse($conflict->isAccepted());
        self::assertSame(SequenceDecision::STATUS_CONFLICT, $conflict->status);
        self::assertSame(5, $conflict->nextFloor->maxSequence);
        self::assertSame($d2, $conflict->nextFloor->lastDigest);

        $regression = $guard->compare($advance->nextFloor, 'receipts', 4, $d1);
        self::assertFalse($regression->isAccepted());
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $regression->status);
        self::assertSame(5, $regression->nextFloor->maxSequence);
    }

    public function test_rejects_invalid_inputs_and_stream_mismatch(): void
    {
        $guard = new SequenceGuard;
        $digest = str_repeat('0', 64);
        $floor = new SequenceFloor('receipts', 3, $digest);

        $this->assertThrowsCode('invalid_stream', static fn (): SequenceDecision => $guard->compare(null, '', 1, $digest));
        $this->assertThrowsCode('invalid_sequence', static fn (): SequenceDecision => $guard->compare(null, 'receipts', 0, $digest));
        $this->assertThrowsCode('invalid_digest', static fn (): SequenceDecision => $guard->compare(null, 'receipts', 1, 'not-hex'));
        $this->assertThrowsCode('invalid_digest', static fn (): SequenceDecision => $guard->compare(null, 'receipts', 1, str_repeat('A', 64)));
        $this->assertThrowsCode('sequence_stream_mismatch', static fn (): SequenceDecision => $guard->compare($floor, 'releases', 4, $digest));
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException with errorCode '{$expectedCode}'.");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
