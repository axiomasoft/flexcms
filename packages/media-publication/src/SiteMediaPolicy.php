<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Contracts\MediaPolicy;
use CoreX\Media\Data\AttachmentInput;
use CoreX\Media\Data\MediaAction;
use CoreX\Media\Data\MediaContext;
use CoreX\Media\Data\MediaFileRef;
use CoreX\Media\Data\MediaSubject;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\UploadAttempt;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final readonly class SiteMediaPolicy implements MediaPolicy
{
    public function __construct(private UploadAttempt $attempt) {}

    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool
    {
        if (! app(SiteDataContext::class)->has() || ! app()->bound(SiteScope::class) || $subject->metadata !== []) {
            return false;
        }
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        try {
            $staff = Access::staff($site, $viewer, $action === MediaAction::Read ? 'read' : 'write');
            if ($staff->actorKind !== $context->actorKind
                || $staff->actorId !== $context->actorId
                || $staff->tenant->account->id !== $context->tenant->account->id
                || $staff->tenant->workspace?->id !== $context->tenant->workspace?->id
                || $staff->tenant->isBoxed() !== $context->tenant->isBoxed()) {
                return false;
            }
        } catch (Denied) {
            return false;
        }
        $file = $subject->file;
        $link = $subject->attachment;
        $id = $file instanceof MediaFileRef ? $file->id : $link?->fileId;
        $source = is_string($id) && Str::isUuid($id)
            ? DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $id)->first()
            : null;
        if ($action === MediaAction::Store) {
            return ! $source instanceof stdClass && $this->attempt->accepts($subject);
        }
        if (! $source instanceof stdClass
            || $source->revoked_at !== null
            || ($file instanceof MediaFileRef && ($source->sha256 !== $file->sha256
                || $source->purpose !== $file->kind || $file->state !== 'ready'))) {
            return false;
        }
        $fileRef = is_string($source->file_ref) ? $source->file_ref : null;
        if ($fileRef === null || ! app()->bound(RestrictionJournal::class) || ! app(RestrictionJournal::class)->permits($site, $fileRef, null)) {
            return false;
        }
        if ($action === MediaAction::Read && ! $link instanceof AttachmentInput) {
            return true;
        }

        return $action === MediaAction::Attach
            && in_array($source->publish_allowed, [true, 1], true)
            && $link instanceof AttachmentInput
            && app()->bound(AttachmentInput::class)
            && app(AttachmentInput::class) === $link
            && $link->fileId === $id
            && $link->entityHandle === SitesModule::NODE
            && app(Authorize::class)->handle($site, $viewer, new ActionRequest('pages', 'edit', ['title'], $link->entityId))->allowed;
    }
}
