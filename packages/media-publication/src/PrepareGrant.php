<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Attachments\Contracts\MediaAttachments;
use CoreX\Media\Conversions\Contracts\ConversionOperations;
use CoreX\Media\Conversions\Enums\ConversionState;
use CoreX\Media\Data\AttachmentInput;
use CoreX\Media\Data\MediaContext;
use CoreX\Media\Data\MediaReadRef;
use CoreX\Media\Exceptions\MediaAccessDenied;
use CoreX\Media\Exceptions\MediaOperationConflict;
use CoreX\Media\Files\Contracts\MediaLibrary;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;

final readonly class PrepareGrant
{
    public function __construct(
        private MediaLibrary $library,
        private MediaAttachments $attachments,
        private ConversionOperations $conversions,
        private BlobStore $blobs,
        private BlobPins $pins,
        private Grants $grants,
    ) {}

    public function handle(SiteScope $site, Viewer $viewer, ImageUse $use): PreparedGrant
    {
        return Access::write($site, $viewer, 'publish', function (MediaContext $context) use ($site, $viewer, $use): PreparedGrant {
            $scope = $site->key()->columns();
            $ref = $use->conversion;
            $file = $use->source;
            if (! Str::isUuid($file->fileId) || $ref->fileId !== $file->fileId || $ref->profile !== 'thumbnail'
                || ! mb_check_encoding([$use->useId, $use->instance], 'UTF-8') || str_contains($use->useId, "\0")
                || trim($use->useId) === '' || strlen($use->useId) > 128 || trim($use->instance) === '' || $use->slot !== 'image') {
                throw new Denied('image_use', 422);
            }
            app(Authorize::class)->handle($site, $viewer, new ActionRequest('pages', 'edit', ['title'], $use->consumer))->enforce();
            $revision = app(PageConsumers::class)->consumerVersion($site, $use->consumer, lock: true);
            if ($revision !== $use->revision) {
                throw new Denied('revision', 409);
            }
            $source = DB::table('mga_sources')->where($scope)->where('file_ref', $file->fileId)
                ->where('source_version', $file->version)->where('sha256', $file->sha256)
                ->where('conversion_ref', $ref->id)->where('publish_allowed', true)->whereNull('revoked_at')
                ->lockForUpdate()->first() ?? throw new Denied('source', 404);
            if (! $this->grants->journal->permits($site, $file->fileId, $use->useId)) {
                throw new Denied('restricted', 410);
            }
            $location = hash('sha256', json_encode([$use->instance, $use->slot], JSON_THROW_ON_ERROR));
            $slot = hash('sha256', json_encode([$revision, $location, $use->useId], JSON_THROW_ON_ERROR));
            try {
                AllowPublication::checkProfile();
                $first = $this->conversions->inspect($context, $ref);
                if ($first->state !== ConversionState::Ready) {
                    throw new Denied('media_not_ready', 409);
                }
                $read = $this->library->readConversion($context, $file->fileId, $ref->profile);
                if (! $read instanceof MediaReadRef || $read->fileId !== $file->fileId || $first->blobRef === null || $first->blobRef === '' || $first->sha256 !== $read->sha256) {
                    throw new Denied('receipt', 409);
                }
                $proof = VerifyDerivative::handle(($read->openStream)(), $read->sha256, $read->sizeBytes,
                    $read->mimeType, $first->width, $first->height);
                if ($proof !== VerifyDerivative::handle($this->blobs->read($first->blobRef), $read->sha256,
                    $read->sizeBytes, $read->mimeType, $first->width, $first->height)) {
                    throw new Denied('blob_mismatch', 409);
                }
                $link = new AttachmentInput($file->fileId, SitesModule::NODE, $use->consumer, $slot);
                if (app()->bound(AttachmentInput::class)) {
                    throw new Denied('nested_attachment', 409);
                }
                app()->instance(AttachmentInput::class, $link);
                try {
                    $this->attachments->attach($context, $link);
                } finally {
                    app()->forgetInstance(AttachmentInput::class);
                }
                $recheckedRef = $this->library->requestConversion($context, $file->fileId, $ref->profile);
                if ($recheckedRef->id !== $ref->id
                    || $recheckedRef->fileId !== $ref->fileId
                    || $recheckedRef->profile !== $ref->profile
                    || (array) $this->conversions->inspect($context, $ref) !== (array) $first) {
                    throw new Denied('receipt_changed', 409);
                }
            } catch (MediaAccessDenied|MediaOperationConflict) {
                throw new Denied('conversion_changed', 409);
            }
            Access::staff($site, $viewer, 'publish');
            if (! $this->grants->journal->permits($site, $file->fileId, $use->useId)) {
                throw new Denied('restricted', 410);
            }
            $key = $scope + ['use_id' => $use->useId, 'profile' => Grants::PROFILE];
            $values = $key + [
                'locale' => $site->locale, 'consumer' => $use->consumer, 'location_hash' => $location,
                'file_ref' => $file->fileId, 'source_version' => $file->version, 'conversion_ref' => $ref->id,
                'blob_ref' => $first->blobRef, 'sha256' => $read->sha256, 'mime_type' => $read->mimeType,
                'size_bytes' => $read->sizeBytes, 'width' => $first->width, 'height' => $first->height,
            ];
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [json_encode($key, JSON_THROW_ON_ERROR)]);
            $existing = DB::table('mga_grants')->where($key)->lockForUpdate()->first();
            if ($existing instanceof stdClass) {
                foreach ($values as $field => $value) {
                    if ($value !== $existing->$field) {
                        throw new Denied('use_conflict', 409);
                    }
                }
                $this->grants->allowed($site, $source, $existing);

                return PreparedGrant::fromRow($existing);
            }
            $values += ['grant_id' => (string) Str::uuid(), 'version' => 1, 'prepared_at' => now()];
            DB::table('mga_grants')->insert($values);
            $this->pins->pin($first->blobRef, Grants::OWNER, $values['grant_id']);

            return PreparedGrant::fromRow((object) $values);
        });
    }
}
