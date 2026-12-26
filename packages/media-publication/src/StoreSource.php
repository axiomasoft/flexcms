<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Data\MediaContext;
use CoreX\Media\Data\MediaFileRef;
use CoreX\Media\Data\UploadFile;
use CoreX\Media\Data\UploadInput;
use CoreX\Media\Exceptions\MediaAccessDenied;
use CoreX\Media\Exceptions\MediaOperationConflict;
use CoreX\Media\Files\Contracts\MediaLibrary;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\UploadAttempt;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class StoreSource
{
    public function __construct(private MediaLibrary $library, private UploadAttempt $attempt) {}

    public function handle(SiteScope $site, Viewer $viewer, SourceUpload $upload): SourceRef
    {
        return Access::write($site, $viewer, 'write', function (MediaContext $context) use ($site, $upload): SourceRef {
            if ($upload->purpose !== 'attachment' || trim($upload->uploadId) === '' || strlen($upload->uploadId) > 128
                || ! mb_check_encoding([$upload->uploadId, $upload->name], 'UTF-8')
                || $upload->name === '' || strpbrk($upload->name, "/\\\0") !== false) {
                throw new Denied('upload', 422);
            }
            $bytes = $upload->bytes;
            [$mime, $width, $height] = VerifyDerivative::image($bytes, false);
            $digest = hash('sha256', $bytes);
            $scope = $site->key()->columns();
            $key = hash('sha256', json_encode(['media.upload.v1', $scope, $context->actorKind, $context->actorId,
                $upload->uploadId], JSON_THROW_ON_ERROR));
            $identity = $scope + ['subject_id' => $context->actorId, 'request_key' => $key, 'purpose' => $upload->purpose,
                'input_hash' => hash('sha256', json_encode([$upload->name, $upload->purpose, $digest, $mime, $width, $height], JSON_THROW_ON_ERROR)),
                'sha256' => $digest, 'source_version' => 1];
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
            $input = new UploadInput($key, new UploadFile($bytes, $upload->name, true, strlen($bytes), $mime), $upload->purpose);
            try {
                [$file, $created] = $this->attempt->run($input, fn (): MediaFileRef => $this->library->store($context, $input));
            } catch (MediaOperationConflict|MediaAccessDenied) {
                throw new Denied('source_conflict', 409);
            }
            if ($file->sha256 !== $digest || $file->sizeBytes !== strlen($bytes) || $file->mimeType !== $mime
                || $file->kind !== $upload->purpose || $file->state !== 'ready') {
                throw new Denied('source_mismatch', 409);
            }
            $owner = DB::table('mga_sources')->where('installation_id', $site->installationId)->where('file_ref', $file->id);
            if ($created && ! (clone $owner)->exists()) {
                $owner->insert($identity + ['file_ref' => $file->id]);
            } elseif ($created || ! $owner->where($identity)->whereNull('revoked_at')->lockForUpdate()->first() instanceof stdClass) {
                throw new Denied('unbound_source', 409);
            }

            return new SourceRef($file->id, 1, $digest);
        });
    }
}
