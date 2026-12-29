<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients;

use FlexCMS\Trust\Verify\Data\ExternalCheckpoint;
use FlexCMS\Trust\Verify\Data\ReceiptDecision;
use FlexCMS\Trust\Verify\Data\SequenceDecision;
use FlexCMS\Trust\Verify\Data\SequenceFloor;
use FlexCMS\Trust\Verify\Data\VerifiedReceipt;
use FlexCMS\Trust\Verify\SequenceGuard;
use FlexCMS\Trust\Verify\TrustException;

final readonly class ApplyReceipt
{
    public function __construct(
        private SequenceGuard $sequenceGuard = new SequenceGuard,
    ) {}

    public function handle(
        VerifiedReceipt $receipt,
        ?SequenceFloor $currentFloor = null,
        ?ExternalCheckpoint $externalCheckpoint = null,
    ): ReceiptDecision {
        $stream = "entitlement:{$receipt->issuer}:{$receipt->installationId}";

        if ($externalCheckpoint instanceof ExternalCheckpoint) {
            if ($externalCheckpoint->stream !== $stream) {
                throw new TrustException('checkpoint_stream_mismatch', 'apply_receipt', 'External checkpoint stream mismatch.', 409);
            }
            if ($currentFloor instanceof SequenceFloor) {
                if ($externalCheckpoint->sequence > $currentFloor->maxSequence) {
                    throw new TrustException(
                        'checkpoint_rollback_detected',
                        'apply_receipt',
                        'External checkpoint is ahead of local receipt floor; disputed update blocked.',
                        409,
                        ['localSequence' => $currentFloor->maxSequence, 'checkpointSequence' => $externalCheckpoint->sequence],
                    );
                }
                if ($externalCheckpoint->sequence === $currentFloor->maxSequence
                    && ! hash_equals($externalCheckpoint->digest, $currentFloor->lastDigest)) {
                    throw new TrustException(
                        'checkpoint_digest_mismatch',
                        'apply_receipt',
                        'External checkpoint digest disagrees with local floor.',
                        409,
                    );
                }
            }
            if ($receipt->sequence < $externalCheckpoint->sequence) {
                throw new TrustException(
                    'sequence_regression',
                    'apply_receipt',
                    'Candidate receipt regresses behind external checkpoint sequence.',
                    409,
                );
            }
            if ($receipt->sequence === $externalCheckpoint->sequence
                && ! hash_equals($externalCheckpoint->digest, $receipt->envelopeDigest)) {
                throw new TrustException(
                    'sequence_conflict',
                    'apply_receipt',
                    'Candidate receipt conflicts with external checkpoint at same sequence.',
                    409,
                );
            }
        }

        $decision = $this->sequenceGuard->compare(
            floor: $currentFloor,
            stream: $stream,
            sequence: $receipt->sequence,
            digest: $receipt->envelopeDigest,
        );

        if ($decision->status === SequenceDecision::STATUS_CONFLICT) {
            throw new TrustException(
                'sequence_conflict',
                'apply_receipt',
                "Receipt sequence {$receipt->sequence} conflicts with previously accepted digest.",
                409,
                ['stream' => $stream, 'sequence' => $receipt->sequence],
            );
        }

        if ($decision->status === SequenceDecision::STATUS_REGRESSION) {
            throw new TrustException(
                'sequence_regression',
                'apply_receipt',
                "Receipt sequence {$receipt->sequence} regresses below accepted maximum {$currentFloor?->maxSequence}.",
                409,
                ['stream' => $stream, 'sequence' => $receipt->sequence],
            );
        }

        return new ReceiptDecision(
            decision: $decision->status,
            floor: $decision->nextFloor,
            receipt: $receipt,
        );
    }
}
