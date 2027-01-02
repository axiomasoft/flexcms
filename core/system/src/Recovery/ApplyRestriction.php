<?php

declare(strict_types=1);

namespace Flex\System\Recovery;

use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Flex\System\Recovery\Data\RestrictionReceipt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final readonly class ApplyRestriction
{
    /**
     * Applies a single verified restriction record inside one PostgreSQL transaction on `$app`,
     * locking `sys_installations`, checking position/previousDigest/level/owner, invoking the owner
     * handler on `intent` (and advancing cursor without double-mutating owner version on `confirmed`),
     * and recording `stp_steps` + updating `sys_installations.restriction_position/restriction_digest`.
     *
     * @param  callable(ConnectionInterface, RecordedRestriction): int  $ownerHandler  Returns number of owner mutations applied
     * @return array{receipt: RestrictionReceipt, mutations: int}
     */
    public function handle(
        ConnectionInterface $app,
        RecordedRestriction $record,
        callable $ownerHandler,
        string $operationId,
    ): array {
        $this->validateRecord($record);

        return $app->transaction(function () use ($app, $record, $ownerHandler, $operationId): array {
            $marker = $app->table('sys_installations')
                ->where('installation_id', $record->installationId)
                ->lockForUpdate()
                ->first();

            if (! is_object($marker)) {
                throw new RecoveryException('apply_restriction', 'installation_not_found', 'Installation marker not found.');
            }

            $curPos = is_int($marker->restriction_position ?? null) || is_numeric($marker->restriction_position ?? null)
                ? (int) $marker->restriction_position
                : 0;
            $curDigest = is_string($marker->restriction_digest ?? null) ? $marker->restriction_digest : null;
            $restoreEpoch = is_string($marker->restore_epoch ?? null) ? $marker->restore_epoch : '';

            // A cursor proves progress, not the current state of a restored owner row.
            // Reapply the idempotent denial under the same lock without moving the cursor.
            if ($curPos >= $record->position) {
                $stepKey = 'restriction.'.$record->position.'.'.$record->changeId.'.'.$record->stage;
                $existingRow = $app->table('sys_restrictions')
                    ->where('installation_id', $record->installationId)
                    ->where('position', $record->position)
                    ->first();

                $postDigest = is_object($existingRow) && is_string($existingRow->entry_digest ?? null)
                    ? $existingRow->entry_digest
                    : hash('sha256', $record->rawBytes);

                return [
                    'receipt' => new RestrictionReceipt(
                        installationId: $record->installationId,
                        restoreEpoch: $restoreEpoch,
                        changeId: $record->changeId,
                        siteId: $record->siteId,
                        owner: $record->owner,
                        objectRef: $record->objectRef,
                        action: $record->action,
                        appliedPosition: $record->position,
                        recordedAt: $record->recordedAt,
                        postconditionDigest: $postDigest,
                    ),
                    'mutations' => $record->stage === 'intent' ? $ownerHandler($app, $record) : 0,
                ];
            }

            if ($record->previous !== $curPos || $curDigest === null || ! hash_equals($curDigest, $record->previousDigest)) {
                throw new RecoveryException(
                    'apply_restriction',
                    'restriction_cursor_mismatch',
                    "Restriction position/digest mismatch: DB at {$curPos}, record expects previous {$record->previous}.",
                );
            }

            $mutations = 0;
            if ($record->stage === 'intent') {
                $mutations = $ownerHandler($app, $record);
            }

            $postDigest = hash('sha256', $record->installationId.'|'.$record->position.'|'.$record->digest.'|'.$mutations);
            $stepKey = 'restriction.'.$record->position.'.'.$record->changeId.'.'.$record->stage;
            $opUuid = Str::isUuid($operationId) ? $operationId : $this->deterministicUuid($operationId);
            $siteUuid = ($record->siteId !== null && Str::isUuid($record->siteId)) ? $record->siteId : null;

            $app->table('sys_restrictions')->updateOrInsert(
                [
                    'installation_id' => $record->installationId,
                    'position' => $record->position,
                ],
                [
                    'change_id' => Str::isUuid($record->changeId) ? $record->changeId : $opUuid,
                    'phase' => $record->stage,
                    'owner' => $record->owner,
                    'target_ref' => $record->objectRef,
                    'entry_digest' => $record->digest,
                    'applied_at' => now(),
                ],
            );

            $app->table('sys_installations')
                ->where('installation_id', $record->installationId)
                ->update([
                    'restriction_position' => $record->position,
                    'restriction_digest' => $record->digest,
                ]);

            return [
                'receipt' => new RestrictionReceipt(
                    installationId: $record->installationId,
                    restoreEpoch: $restoreEpoch,
                    changeId: $record->changeId,
                    siteId: $record->siteId,
                    owner: $record->owner,
                    objectRef: $record->objectRef,
                    action: $record->action,
                    appliedPosition: $record->position,
                    recordedAt: $record->recordedAt,
                    postconditionDigest: $postDigest,
                ),
                'mutations' => $mutations,
            ];
        });
    }

    private function validateRecord(RecordedRestriction $record): void
    {
        if (! in_array($record->stage, ['intent', 'confirmed'], true)) {
            throw new RecoveryException('apply_restriction', 'invalid_restriction_stage', "Invalid stage '{$record->stage}'.");
        }
        if (in_array($record->owner, RestrictionJournal::INSTALLATION_LEVEL_OWNERS, true) && $record->siteId !== null) {
            throw new RecoveryException('apply_restriction', 'invalid_site_level', 'Installation-level restriction must have siteId = null.');
        }
        if (in_array($record->owner, RestrictionJournal::SITE_LEVEL_OWNERS, true) && ($record->siteId === null || $record->siteId === '')) {
            throw new RecoveryException('apply_restriction', 'missing_site_id', 'Site-level restriction requires siteId.');
        }
    }

    private function deterministicUuid(string $seed): string
    {
        $h = hash('sha256', 'flexcms.recovery.op.'.$seed);

        return sprintf('%s-%s-7%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }
}
