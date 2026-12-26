<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Vaulter\Media\Contracts\Cas\BlobPins;

final readonly class ReleaseGrantPin
{
    public function __construct(
        private Grants $grants,
        private ActiveGrantUses $manifest,
        private Retention $retention,
        private BlobPins $pins,
    ) {}

    public function handle(SiteScope $site, Viewer $viewer, GrantRef $ref): bool
    {
        return Access::write($site, $viewer, 'publish', function () use ($site, $ref): bool {
            [$source, $grant] = $this->grants->pair($site, $ref, true);
            if ($grant->released_at !== null) {
                return false;
            }
            if ($this->manifest->contains($site, $ref) || ! $this->retention->canRelease($site, $ref)) {
                throw new Denied('retained', 409);
            }
            $fileRef = is_string($source->file_ref) ? $source->file_ref : throw new Denied('integrity', 503);
            $useId = is_string($grant->use_id) ? $grant->use_id : throw new Denied('integrity', 503);
            $blobRef = is_string($grant->blob_ref) ? $grant->blob_ref : throw new Denied('integrity', 503);
            $grantId = is_string($grant->grant_id) ? $grant->grant_id : throw new Denied('integrity', 503);

            $owner = $source->revoked_at !== null ? $source : $grant;
            $target = $source->revoked_at !== null ? 'source:'.$fileRef : 'use:'.$useId;
            if ($owner->revoked_at !== null) {
                $changeId = is_string($owner->change_id) ? $owner->change_id : throw new Denied('integrity', 503);
                $journalPos = is_int($owner->journal_position) ? $owner->journal_position : throw new Denied('integrity', 503);
                $verified = $this->grants->journal->confirmed($site, $changeId, $target, $journalPos);
            } else {
                $verified = $this->grants->journal->permits($site, $fileRef, $useId);
            }
            if (! $verified) {
                throw new Denied('journal_pending', 409);
            }
            $this->pins->unpin($blobRef, Grants::OWNER, $grantId);
            $this->grants->query($site, $ref)->update(['released_at' => now()]);

            return true;
        });
    }
}
