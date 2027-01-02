<?php

declare(strict_types=1);

namespace Flex\System\Recovery;

use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Flex\System\Recovery\Data\AuthenticatedCheckpoint;
use Flex\System\Recovery\Data\ReplayReport;
use Flex\System\Recovery\Data\RestoredCheckpoint;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Database\ConnectionInterface;

final readonly class ReplayRestrictions
{
    /** @param iterable<RestrictionOwner> $owners */
    public function __construct(
        private ApplyRestriction $apply = new ApplyRestriction,
        private ReadInstallationMarker $readMarker = new ReadInstallationMarker,
        #[Tag(RestrictionOwner::class)] private iterable $owners = [],
    ) {}

    /**
     * Replays every verified intent, including restrictions preceding the restored marker.
     * Safe to invoke multiple times (idempotent).
     * Verifies phase pairing (`intent` + `confirmed` with identical base attributes) and refuses unknown owners.
     *
     * @param  array<string, callable(ConnectionInterface, RecordedRestriction): int>  $ownerHandlers  Idempotent as required by RestrictionOwner.
     */
    public function through(
        ConnectionInterface $app,
        RestoredCheckpoint $restored,
        AuthenticatedCheckpoint $external,
        RestrictionJournal $journal,
        array $ownerHandlers,
        string $operationId,
    ): ReplayReport {
        foreach ($this->owners as $owner) {
            $name = $owner->owner();
            if ($name === '' || isset($ownerHandlers[$name])) {
                throw new RecoveryException('replay_restrictions', 'invalid_owner', 'Each restriction owner must be registered exactly once.');
            }
            $ownerHandlers[$name] = $owner->replay(...);
        }

        [$base, $chain] = $journal->replayHistory($restored->installationId, $external);
        $this->checkCursors($app, $restored, $external, $base, $chain);

        // Validate owner existence and phase attribute consistency BEFORE mutating DB.
        /** @var array<string, RecordedRestriction> $intentsByChange */
        $intentsByChange = [];
        /** @var array<string, true> $confirmedChanges */
        $confirmedChanges = [];

        foreach ($chain as $rec) {
            if (! isset($ownerHandlers[$rec->owner])) {
                throw new RecoveryException(
                    'replay_restrictions',
                    'unknown_owner',
                    "No recovery owner handler registered for '{$rec->owner}'.",
                    ['owner' => $rec->owner, 'position' => $rec->position],
                );
            }

            if ($rec->stage === 'intent') {
                if (isset($intentsByChange[$rec->changeId])) {
                    throw new RecoveryException(
                        'replay_restrictions',
                        'duplicate_intent',
                        "Duplicate intent for changeId '{$rec->changeId}'.",
                    );
                }
                $intentsByChange[$rec->changeId] = $rec;
            } elseif ($rec->stage === 'confirmed') {
                if (isset($confirmedChanges[$rec->changeId])) {
                    throw new RecoveryException('replay_restrictions', 'duplicate_confirmation', 'Duplicate confirmation for a restriction.');
                }
                $intent = $intentsByChange[$rec->changeId] ?? null;
                if ($intent === null) {
                    throw new RecoveryException(
                        'replay_restrictions',
                        'missing_intent_phase',
                        "Confirmed record at pos {$rec->position} lacks intent phase for '{$rec->changeId}'.",
                    );
                }
                if ($intent->siteId !== $rec->siteId
                    || $intent->owner !== $rec->owner
                    || $intent->objectRef !== $rec->objectRef
                    || $intent->action !== $rec->action) {
                    throw new RecoveryException(
                        'replay_restrictions',
                        'restriction_phase_mismatch',
                        "Confirmed record changed attributes for changeId '{$rec->changeId}'.",
                    );
                }
                $confirmedChanges[$rec->changeId] = true;
            } else {
                throw new RecoveryException('replay_restrictions', 'invalid_stage', "Unsupported stage '{$rec->stage}'.");
            }
        }

        $totalMutations = 0;
        $replayedChangeIds = [];
        foreach ($chain as $rec) {
            $res = $this->apply->handle($app, $rec, $ownerHandlers[$rec->owner], $operationId);
            $totalMutations += $res['mutations'];
            $replayedChangeIds[$rec->changeId] = $rec->changeId;
        }

        // Pending intents without confirmed phase STILL closed local access above,
        // but keep recovery blocked from opening until confirmation completes.
        $pendingIntents = [];
        foreach (array_keys($intentsByChange) as $cid) {
            if (! isset($confirmedChanges[$cid])) {
                $pendingIntents[] = $cid;
            }
        }

        $afterMarker = $this->readMarker->on($app);
        // An unavailable or changed journal during a lock wait cannot authorize reopening.
        $journal->replayHistory($restored->installationId, $external);
        $complete = $pendingIntents === []
            && $afterMarker->installationId === $restored->installationId
            && $afterMarker->restrictionPosition === $external->position
            && $afterMarker->restrictionDigest !== null
            && hash_equals($afterMarker->restrictionDigest, $external->digest);

        return new ReplayReport(
            complete: $complete,
            reasonCode: $pendingIntents !== [] ? 'unconfirmed_restriction_intent' : ($complete ? 'replayed' : 'cursor_not_advanced'),
            fromPosition: $restored->restrictionPosition,
            toPosition: $afterMarker->restrictionPosition,
            finalDigest: $afterMarker->restrictionDigest ?? '',
            replayedChangeIds: array_values($replayedChangeIds),
            pendingIntents: $pendingIntents,
            ownerMutations: $totalMutations,
        );
    }

    /** @param list<RecordedRestriction> $chain */
    private function checkCursors(
        ConnectionInterface $app,
        RestoredCheckpoint $restored,
        AuthenticatedCheckpoint $external,
        AuthenticatedCheckpoint $base,
        array $chain,
    ): void {
        if ($external->position < $restored->restrictionPosition) {
            throw new RecoveryException('restriction_journal', 'restriction_regression', 'External checkpoint position is behind restored DB position.');
        }
        // Both the backup and a partially replayed database must lie on the verified history.
        $digestAt = static fn (int $position): ?string => $position === $base->position
            ? $base->digest
            : ($chain[$position - $base->position - 1]->digest ?? null);
        if ($digestAt($restored->restrictionPosition) !== $restored->restrictionDigest) {
            throw new RecoveryException('restriction_journal', 'restriction_digest_mismatch', 'Restored checkpoint is not on the verified chain.');
        }
        $marker = $this->readMarker->on($app);
        if ($marker->installationId !== $restored->installationId
            || $marker->restrictionPosition < $restored->restrictionPosition
            || $marker->restrictionDigest === null
            || $digestAt($marker->restrictionPosition) !== $marker->restrictionDigest) {
            throw new RecoveryException('replay_restrictions', 'restriction_cursor_mismatch', 'Installation marker is not on the verified chain.');
        }
    }
}
