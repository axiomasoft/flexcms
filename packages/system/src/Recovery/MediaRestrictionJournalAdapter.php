<?php

declare(strict_types=1);

namespace FlexCMS\System\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\System\Recovery\Data\RestrictionIntent;
use FlexCMS\System\Recovery\Data\RestrictionReceipt;
use Illuminate\Support\Facades\DB;

/**
 * Bridges media restriction checks directly to the external operator-owned `RestrictionJournal`.
 */
final class MediaRestrictionJournalAdapter
{
    public bool $failConfirmOnce = false;

    public function __construct(
        private readonly RestrictionJournal $journal,
        private readonly string $installationId,
    ) {}

    public function permits(ExecutionContext $site, string $fileId, ?string $useId): bool
    {
        if (! $this->journal->permits($this->installationId, $site->scope->scopeId, 'media', 'source:'.$fileId)) {
            return false;
        }
        if ($useId !== null && ! $this->journal->permits($this->installationId, $site->scope->scopeId, 'media', 'use:'.$useId)) {
            return false;
        }

        return true;
    }

    public function intent(ExecutionContext $site, string $changeId, string $target): int
    {
        $epoch = (string) DB::table('sys_installations')->where('installation_id', $this->installationId)->value('restore_epoch');
        $recorded = $this->journal->begin(new RestrictionIntent(
            installationId: $this->installationId,
            restoreEpoch: $epoch,
            changeId: $changeId,
            siteId: $site->scope->scopeId,
            owner: 'media',
            objectRef: $target,
            action: 'revoke',
            recordedAt: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
        ));

        DB::table('sys_installations')
            ->where('installation_id', $this->installationId)
            ->update([
                'restriction_position' => $recorded->position,
                'restriction_digest' => $recorded->digest,
            ]);

        return $recorded->position;
    }

    public function confirmed(ExecutionContext $site, string $changeId, string $target, int $position): bool
    {
        foreach ($this->journal->records($this->installationId) as $rec) {
            if ($rec->stage === 'confirmed'
                && $rec->changeId === $changeId
                && $rec->siteId === $site->scope->scopeId
                && $rec->owner === 'media'
                && $rec->objectRef === $target
                && $rec->position >= $position) {
                return true;
            }
        }

        return false;
    }

    public function confirm(ExecutionContext $site, string $changeId, string $target, int $position): void
    {
        if ($this->failConfirmOnce) {
            $this->failConfirmOnce = false;
            throw new RecoveryException('restriction_journal', 'simulated_confirm_interrupt', 'Simulated interruption between intent and confirm.');
        }

        $epoch = (string) DB::table('sys_installations')->where('installation_id', $this->installationId)->value('restore_epoch');
        $confirmed = $this->journal->confirm(new RestrictionReceipt(
            installationId: $this->installationId,
            restoreEpoch: $epoch,
            changeId: $changeId,
            siteId: $site->scope->scopeId,
            owner: 'media',
            objectRef: $target,
            action: 'revoke',
            appliedPosition: $position,
            recordedAt: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            postconditionDigest: hash('sha256', "{$this->installationId}|{$site->scope->scopeId}|{$changeId}|{$target}|{$position}"),
        ));

        DB::table('sys_installations')
            ->where('installation_id', $this->installationId)
            ->update([
                'restriction_position' => $confirmed->position,
                'restriction_digest' => $confirmed->digest,
            ]);
    }
}
