<?php

declare(strict_types=1);

namespace Flex\Dam\Attachments\Laravel;

use Flex\Dam\Attachments\Contracts\MediaAttachments;
use Flex\Dam\Contracts\MediaPolicy;
use Flex\Dam\Data\AttachmentInput;
use Flex\Dam\Data\AttachmentRef;
use Flex\Dam\Data\MediaAction;
use Flex\Dam\Data\MediaContext;
use Flex\Dam\Data\MediaFileRef;
use Flex\Dam\Data\MediaSubject;
use Flex\Dam\Exceptions\MediaAccessDenied;
use Flex\Dam\Exceptions\MediaOperationConflict;
use Flex\Dam\Internal\MediaBlobs;
use Flex\Dam\Internal\MediaOperationStore;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;
use Flex\Kernel\Support\TypedValue;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlMediaAttachments implements MediaAttachments
{
    public function __construct(private ConnectionInterface $connection, private MediaPolicy $policy, private ClockInterface $clock, private MediaBlobs $blobs, private MediaOperationStore $operations, private DataScopeAuthorizer $records) {}

    public function attach(MediaContext $context, AttachmentInput $input): void
    {
        $this->blobs->assertContext(connection: $this->connection, context: $context);

        if (! $this->policy->allows(context: $context, action: MediaAction::Attach, subject: new MediaSubject(attachment: $input))) {
            throw new MediaAccessDenied('Media attachment is denied.');
        }

        $this->connection->transaction(function () use ($context, $input): void {
            $scope = $this->operations->currentConversionScope();

            if (! $this->records->authorize(scope: $scope, record: new RecordRef(entity: $input->entityHandle, id: $input->entityId), fields: new FieldSelection([]), use: FieldUse::Write)->allowed) {
                throw new MediaAccessDenied('Related record access denied.');
            }
            ReferenceWrites::enlist(connection: $this->connection, scope: $scope, producer: 'flexcms/dam', kind: 'attachment', witness: ['entity' => $input->entityHandle]);
            $file = $this->connection->table('med_files')->where($this->operations->conversionIdentity($this->operations->currentConversionScope()))->where('id', $input->fileId)->where('account_id', $context->tenant->account->id)->lockForUpdate()->first();

            if ($file === null || $file->state !== 'ready') {
                throw new MediaOperationConflict('Media file is unavailable.');
            }

            if (! $this->policy->allows(context: $context, action: MediaAction::Attach, subject: new MediaSubject(file: new MediaFileRef(id: TypedValue::text($file->id), kind: TypedValue::text($file->kind), mimeType: TypedValue::text($file->mime_type), sizeBytes: TypedValue::integer($file->size_bytes), sha256: TypedValue::text($file->sha256), state: $file->state), attachment: $input))) {
                throw new MediaAccessDenied('Media attachment is denied.');
            }

            $this->connection->table('med_relations')->updateOrInsert(
                [...$this->operations->conversionIdentity($scope), 'file_id' => $input->fileId, 'entity_handle' => $input->entityHandle, 'entity_id' => $input->entityId, 'slot' => $input->slot],
                ['created_at' => $this->clock->now(), 'updated_at' => $this->clock->now()],
            );
        });
    }

    public function detach(MediaContext $context, AttachmentInput $input): void
    {
        $this->blobs->assertContext(connection: $this->connection, context: $context);

        if (! $this->policy->allows(context: $context, action: MediaAction::Detach, subject: new MediaSubject(attachment: $input))) {
            throw new MediaAccessDenied('Media detachment is denied.');
        }

        $this->connection->transaction(function () use ($context, $input): void {
            $scope = $this->operations->currentConversionScope();

            if (! $this->records->authorize(scope: $scope, record: new RecordRef(entity: $input->entityHandle, id: $input->entityId), fields: new FieldSelection([]), use: FieldUse::Write)->allowed) {
                throw new MediaAccessDenied('Related record access denied.');
            }
            ReferenceWrites::enlist(connection: $this->connection, scope: $scope, producer: 'flexcms/dam', kind: 'attachment', witness: ['entity' => $input->entityHandle]);
            $file = $this->connection->table('med_files')->where($this->operations->conversionIdentity($this->operations->currentConversionScope()))->where('id', $input->fileId)->where('account_id', $context->tenant->account->id)->lockForUpdate()->first();

            if ($file === null) {
                throw new MediaOperationConflict('Media file is unavailable.');
            }

            if (! $this->policy->allows(context: $context, action: MediaAction::Detach, subject: new MediaSubject(file: new MediaFileRef(id: TypedValue::text($file->id), kind: TypedValue::text($file->kind), mimeType: TypedValue::text($file->mime_type), sizeBytes: TypedValue::integer($file->size_bytes), sha256: TypedValue::text($file->sha256), state: TypedValue::text($file->state)), attachment: $input))) {
                throw new MediaAccessDenied('Media detachment is denied.');
            }
            $this->connection->table('med_relations')->where([
                'file_id' => $input->fileId,
                'entity_handle' => $input->entityHandle,
                'entity_id' => $input->entityId,
                'slot' => $input->slot,
            ])->delete();
        });
    }

    /** @return list<AttachmentRef> */
    public function usages(MediaContext $context, string $fileId, int $limit = 50): array
    {
        $this->blobs->assertContext(connection: $this->connection, context: $context);

        if ($limit < 1 || $limit > 50) {
            throw new MediaOperationConflict('Media usage limit is invalid.');
        }

        $file = $this->connection->table('med_files')->where($this->operations->conversionIdentity($this->operations->currentConversionScope()))->where('id', $fileId)->where('account_id', $context->tenant->account->id)->first();

        if ($file === null || ! $this->policy->allows(context: $context, action: MediaAction::Read, subject: new MediaSubject(new MediaFileRef(id: TypedValue::text($file->id), kind: TypedValue::text($file->kind), mimeType: TypedValue::text($file->mime_type), sizeBytes: TypedValue::integer($file->size_bytes), sha256: TypedValue::text($file->sha256), state: TypedValue::text($file->state))))) {
            throw new MediaAccessDenied('Media usage lookup is denied.');
        }

        $scope = $this->operations->currentConversionScope();
        $visible = [];
        foreach ($this->connection->table('med_relations')->where($this->operations->conversionIdentity($scope))->where('file_id', $fileId)->lazyById(100) as $row) {
            $record = new RecordRef(entity: TypedValue::text($row->entity_handle), id: TypedValue::text($row->entity_id));
            $input = new AttachmentInput(fileId: $fileId, entityHandle: $record->entity, entityId: $record->id, slot: TypedValue::text($row->slot));

            if ($this->records->authorize(scope: $scope, record: $record, fields: new FieldSelection([]), use: FieldUse::Read)->allowed
                && $this->policy->allows(context: $context, action: MediaAction::Read, subject: new MediaSubject(attachment: $input))) {
                $visible[] = new AttachmentRef(fileId: $fileId, entityHandle: $record->entity, entityId: $record->id, slot: $input->slot);

                if (count($visible) === $limit) {
                    break;
                }
            }
        }

        return $visible;
    }
}
