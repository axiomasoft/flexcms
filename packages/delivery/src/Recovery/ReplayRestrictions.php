<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Recovery\Data\AuthenticatedCheckpoint;
use FlexCMS\Delivery\Recovery\Data\RecordedRestriction;
use FlexCMS\Delivery\Recovery\Data\ReplayReport;
use FlexCMS\Delivery\Recovery\Data\RestoredCheckpoint;
use Illuminate\Database\ConnectionInterface;

final readonly class ReplayRestrictions
{
    public function __construct(
        private ApplyRestriction $apply = new ApplyRestriction,
        private ReadInstallationMarker $readMarker = new ReadInstallationMarker,
    ) {}

    /**
     * Replays all late restrictions from `$restored` position through `$external` authenticated checkpoint.
     * Safe to invoke multiple times (idempotent).
     * Verifies phase pairing (`intent` + `confirmed` with identical base attributes) and refuses unknown owners.
     *
     * @param  array<string, callable(ConnectionInterface, RecordedRestriction): int>  $ownerHandlers
     */
    public function through(
        ConnectionInterface $app,
        RestoredCheckpoint $restored,
        AuthenticatedCheckpoint $external,
        RestrictionJournal $journal,
        array $ownerHandlers,
        string $operationId,
    ): ReplayReport {
        $chain = $journal->verifyChain(
            installationId: $restored->installationId,
            fromPosition: $restored->restrictionPosition,
            fromDigest: $restored->restrictionDigest,
            expected: $external,
        );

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
            if (! in_array($rec->changeId, $replayedChangeIds, true)) {
                $replayedChangeIds[] = $rec->changeId;
            }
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
        $complete = $pendingIntents === []
            && $afterMarker->restrictionPosition === $external->position
            && $afterMarker->restrictionDigest !== null
            && hash_equals($afterMarker->restrictionDigest, $external->digest);

        return new ReplayReport(
            complete: $complete,
            reasonCode: $pendingIntents !== [] ? 'unconfirmed_restriction_intent' : ($complete ? 'replayed' : 'cursor_not_advanced'),
            fromPosition: $restored->restrictionPosition,
            toPosition: $afterMarker->restrictionPosition,
            finalDigest: $afterMarker->restrictionDigest ?? '',
            replayedChangeIds: $replayedChangeIds,
            pendingIntents: $pendingIntents,
            ownerMutations: $totalMutations,
        );
    }

    /**
     * Built-in owner handler for `media-publication`: revokes ONLY the targeted `use:<id>` or `source:<id>`,
     * never revoking other uses of the same image.
     *
     * @return callable(ConnectionInterface, RecordedRestriction): int
     */
    public static function mediaPublicationHandler(): callable
    {
        return static function (ConnectionInterface $app, RecordedRestriction $rec): int {
            $repo = app('flexcms.recovery.media_grants');
            if (! is_object($repo)) {
                throw new RecoveryException('replay_restrictions', 'media_grants_missing', 'Media grants repository is not bound.');
            }
            if (str_starts_with($rec->objectRef, 'use:')) {
                $useId = substr($rec->objectRef, 4);
                if (! method_exists($repo, 'revokeUse')) {
                    throw new RecoveryException('replay_restrictions', 'media_grants_invalid', 'Media grants repository missing revokeUse().');
                }
                $res = $repo->revokeUse($app, $rec->siteId, $useId, $rec->changeId, $rec->position);

                return is_int($res) ? $res : 0;
            }
            if (str_starts_with($rec->objectRef, 'source:')) {
                $fileRef = substr($rec->objectRef, 7);
                if (! method_exists($repo, 'revokeSource')) {
                    throw new RecoveryException('replay_restrictions', 'media_grants_invalid', 'Media grants repository missing revokeSource().');
                }
                $res = $repo->revokeSource($app, $rec->siteId, $fileRef, $rec->changeId, $rec->position);

                return is_int($res) ? $res : 0;
            }

            throw new RecoveryException('replay_restrictions', 'unsupported_media_target', "Unsupported media objectRef '{$rec->objectRef}'.");
        };
    }

    /**
     * Built-in owner handler for `extensions`: closes `ext_site_grants` for the targeted package on the site.
     *
     * @return callable(ConnectionInterface, RecordedRestriction): int
     */
    public static function extensionsHandler(): callable
    {
        return static function (ConnectionInterface $app, RecordedRestriction $rec): int {
            if (! app()->bound('flexcms.recovery.extension_grants')) {
                throw new RecoveryException('replay_restrictions', 'extension_grants_missing', 'Extension grants repository is not bound.');
            }
            if ($rec->siteId === null) {
                throw new RecoveryException('replay_restrictions', 'missing_site_id', "Extension restriction '{$rec->objectRef}' requires a siteId.");
            }
            $repo = app('flexcms.recovery.extension_grants');

            return $repo->revokeSitePackageGrant($app, $rec->installationId, $rec->siteId, $rec->objectRef);
        };
    }
}
