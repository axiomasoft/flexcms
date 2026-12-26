<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

final readonly class RevokeGrant
{
    public function __construct(private Grants $grants) {}

    /** The external intent survives app rollback. Retry the same change to finish confirmation. */
    public function handle(SiteScope $site, Viewer $viewer, GrantRef $ref, string $changeId, bool $sourceWide = false): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new Denied('revocation_transaction', 409);
        }
        $result = Access::write($site, $viewer, 'publish', function () use ($site, $ref, $changeId, $sourceWide): array {
            [$source, $grant] = $this->grants->pair($site, $ref, true);
            if (trim($changeId) === '' || strlen($changeId) > 128 || ! mb_check_encoding($changeId, 'UTF-8')
                || str_contains($changeId, "\0")) {
                throw new Denied('change_id', 422);
            }
            $fileRef = is_string($source->file_ref) ? $source->file_ref : throw new Denied('integrity', 503);
            $useId = is_string($grant->use_id) ? $grant->use_id : throw new Denied('integrity', 503);
            $target = $sourceWide ? 'source:'.$fileRef : 'use:'.$useId;
            $owner = $sourceWide ? $source : $grant;
            if ($owner->change_id !== null && $owner->change_id !== $changeId) {
                throw new Denied('already_revoked', 409);
            }
            $position = $this->grants->journal->intent($site, $changeId, $target);
            if ($position < 1 || ($owner->journal_position !== null && $owner->journal_position !== $position)) {
                throw new Denied('journal_conflict', 409);
            }
            $receipt = ['change_id' => $changeId, 'journal_position' => $position, 'revoked_at' => now()];
            if ($sourceWide) {
                DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $fileRef)
                    ->whereNull('revoked_at')->update($receipt + ['publish_allowed' => false]);
            } else {
                DB::table('mga_grants')->where($site->key()->columns())->where('use_id', $useId)
                    ->whereNull('revoked_at')->update($receipt);
            }

            return [$target, $position];
        });
        [$target, $position] = $result;
        $this->grants->journal->confirm($site, $changeId, $target, $position);

        return $position;
    }
}
