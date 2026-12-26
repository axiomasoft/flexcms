<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Contracts\MediaPolicy;
use CoreX\Media\Data\{MediaAction, MediaContext, MediaSubject};
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\{Access, UploadAttempt};
use FlexCMS\Sites\{ActionRequest, Authorize, Denied, SiteScope, SitesModule, Viewer};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class SiteMediaPolicy implements MediaPolicy
{
    public function __construct(private UploadAttempt $attempt) {}

    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool
    {
        if (!app(\FlexCMS\Sites\Context\SiteDataContext::class)->has() || !app()->bound(SiteScope::class) || $subject->metadata !== []) {
            return false;
        }
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        try {
            if (Access::staff($site, $viewer, $action === MediaAction::Read ? 'read' : 'write') != $context) {
                return false;
            }
        } catch (Denied) {
            return false;
        }
        $file = $subject->file;
        $link = $subject->attachment;
        $id = $file?->id ?? $link?->fileId;
        $source = Str::isUuid($id) ? DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $id)->first() : null;
        if ($action === MediaAction::Store) {
            return !$source && $this->attempt->accepts($subject);
        }
        if (!$source || $source->revoked_at || ($file && ($source->sha256 !== $file->sha256
            || $source->purpose !== $file->kind || $file->state !== 'ready'))) {
            return false;
        }
        if (!app()->bound(RestrictionJournal::class) || !app(RestrictionJournal::class)->permits($site, $source->file_ref, null)) {
            return false;
        }
        if ($action === MediaAction::Read && !$link) {
            return true;
        }
        return $action === MediaAction::Attach && $source->publish_allowed && $link
            && app()->bound(\CoreX\Media\Data\AttachmentInput::class)
            && app(\CoreX\Media\Data\AttachmentInput::class) === $link
            && $link->fileId === $id && $link->entityHandle === SitesModule::NODE
            && app(Authorize::class)->handle($site, $viewer, new ActionRequest('pages', 'edit', ['title'], $link->entityId))->allowed;
    }
}
