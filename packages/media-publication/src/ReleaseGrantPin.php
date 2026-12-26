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
        return Access::write($site, $viewer, 'publish', function () use ($site, $ref) {
            [$source, $grant] = $this->grants->pair($site, $ref, true);
            if ($grant->released_at) {
                return false;
            }
            if ($this->manifest->contains($site, $ref) || ! $this->retention->canRelease($site, $ref)) {
                throw new Denied('retained', 409);
            }
            $owner = $source->revoked_at ? $source : $grant;
            $target = $source->revoked_at ? 'source:'.$source->file_ref : 'use:'.$grant->use_id;
            $verified = $owner->revoked_at
                ? $this->grants->journal->confirmed($site, $owner->change_id, $target, $owner->journal_position)
                : $this->grants->journal->permits($site, $source->file_ref, $grant->use_id);
            if (! $verified) {
                throw new Denied('journal_pending', 409);
            }
            $this->pins->unpin($grant->blob_ref, Grants::OWNER, $grant->grant_id);
            $this->grants->query($site, $ref)->update(['released_at' => now()]);

            return true;
        });
    }
}
