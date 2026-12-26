<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Recovery\Data\RecordedRestriction;
use FlexCMS\Delivery\Recovery\Data\RestrictionReceipt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final readonly class ApplyRestriction
{
    /**
     * Applies a single verified restriction record inside one PostgreSQL transaction on `$app`,
     * locking `dlv_installations`, checking position/previousDigest/level/owner, invoking the owner
     * handler on `intent` (and advancing cursor without double-mutating owner version on `confirmed`),
     * and recording `dlv_steps` + updating `dlv_installations.restriction_position/restriction_digest`.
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
            $marker = $app->table('dlv_installations')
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

            // Idempotent replay: already at or beyond this position.
            if ($curPos >= $record->position) {
                $stepKey = 'restriction.'.$record->position.'.'.$record->changeId.'.'.$record->stage;
                $existingStep = $app->table('dlv_steps')
                    ->where('installation_id', $record->installationId)
                    ->where('step', $stepKey)
                    ->where('stage', 'done')
                    ->first();

                $postDigest = is_object($existingStep) && is_string($existingStep->postcondition_digest ?? null)
                    ? $existingStep->postcondition_digest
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
                    'mutations' => 0,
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

            $app->table('dlv_steps')->updateOrInsert(
                [
                    'installation_id' => $record->installationId,
                    'operation_id' => $opUuid,
                    'step' => $stepKey,
                ],
                [
                    'site_id' => $siteUuid,
                    'input_hash' => $record->digest,
                    'attempt' => 1,
                    'stage' => 'done',
                    'postcondition_digest' => $postDigest,
                    'result_refs' => json_encode([
                        'position' => $record->position,
                        'changeId' => $record->changeId,
                        'stage' => $record->stage,
                        'owner' => $record->owner,
                        'objectRef' => $record->objectRef,
                        'mutations' => $mutations,
                    ], JSON_THROW_ON_ERROR),
                    'error_code' => null,
                    'updated_at' => now(),
                ],
            );

            $app->table('dlv_installations')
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
