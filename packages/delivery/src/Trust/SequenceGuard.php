<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use FlexCMS\Delivery\Trust\Data\SequenceDecision;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;

final readonly class SequenceGuard
{
    public function compare(?SequenceFloor $floor, string $stream, int $sequence, string $digest): SequenceDecision
    {
        if ($stream === '') {
            throw new TrustException('invalid_stream', 'sequence_guard', 'Sequence stream identifier must be non-empty.', 400);
        }
        if ($sequence < 1) {
            throw new TrustException('invalid_sequence', 'sequence_guard', 'Sequence number must be >= 1.', 400);
        }
        if (! CanonicalJson::isLowerHex($digest, 64)) {
            throw new TrustException('invalid_digest', 'sequence_guard', 'Sequence digest must be 64 lowercase hex chars.', 400);
        }

        if (! $floor instanceof SequenceFloor) {
            return new SequenceDecision(
                status: SequenceDecision::STATUS_NEW,
                nextFloor: new SequenceFloor($stream, $sequence, $digest),
            );
        }

        if ($floor->stream !== $stream) {
            throw new TrustException(
                'sequence_stream_mismatch',
                'sequence_guard',
                "Sequence floor stream '{$floor->stream}' does not match '{$stream}'.",
                400,
            );
        }

        if ($sequence > $floor->maxSequence) {
            return new SequenceDecision(
                status: SequenceDecision::STATUS_NEW,
                nextFloor: new SequenceFloor($stream, $sequence, $digest),
            );
        }

        if ($sequence === $floor->maxSequence) {
            if (hash_equals($floor->lastDigest, $digest)) {
                return new SequenceDecision(
                    status: SequenceDecision::STATUS_EXACT_REPLAY,
                    nextFloor: $floor,
                );
            }

            return new SequenceDecision(
                status: SequenceDecision::STATUS_CONFLICT,
                nextFloor: $floor,
            );
        }

        return new SequenceDecision(
            status: SequenceDecision::STATUS_REGRESSION,
            nextFloor: $floor,
        );
    }
}
