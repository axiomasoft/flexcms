<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\{Denied, ResolveSite, SiteScope, Viewer};
use Illuminate\Support\Facades\DB;
use Vaulter\Media\Contracts\Cas\BlobStore;

final readonly class ReadGrantedImage
{
    public function __construct(private Grants $grants, private ActiveGrantUses $manifest, private BlobStore $blobs) {}

    public function handle(SiteScope $site, Viewer $viewer, GrantRef $ref): string
    {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $site || $viewer != Viewer::guest()
            || app(Viewer::class) != $viewer || !auth()->guest() || DB::transactionLevel()) {
            throw new Denied('hidden', 404);
        }
        $grant = $this->check($site, $ref, null);
        $bytes = VerifyDerivative::handle($this->blobs->read($grant->blob_ref), $grant->sha256,
            $grant->size_bytes, $grant->mime_type, $grant->width, $grant->height);
        DB::transaction(function () use ($site, $ref, $grant) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            if ((array) $grant !== (array) $this->check($site, $ref, false)) {
                throw new Denied('changed', 503);
            }
        });
        return $bytes;
    }

    private function check(SiteScope $site, GrantRef $ref, ?bool $exclusive): object
    {
        app(ResolveSite::class)->assertCurrent($site);
        if (!app(\Packman\Modules\Contracts\Registry\ModuleRegistry::class)->isActive(
            \FlexCMS\Sites\SitesModule::owner(), app(\CoreX\Context\Contracts\TenantContextResolver::class)->current()
        )) {
            throw new Denied('hidden', 404);
        }
        [$source, $grant] = $this->grants->pair($site, $ref, $exclusive);
        if (!$grant->first_published_at) {
            throw new Denied('hidden', 404);
        }
        $this->grants->allowed($site, $source, $grant);
        if (!$this->manifest->contains($site, $ref)) {
            throw new Denied('hidden', 404);
        }
        return $grant;
    }
}
