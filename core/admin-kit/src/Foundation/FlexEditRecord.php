<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use Filament\Resources\Pages\EditRecord;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use Illuminate\Database\Eloquent\Model;

/**
 * Base EditRecord with database transactions enabled, `slots.*` separation,
 * transactional `FormSlotHandler::persist()`, explicit `409 version_conflict` attribution,
 * and `EntityDeleted` event emission on delete (ADR-007, K10).
 */
abstract class FlexEditRecord extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    /** @var array<string, int> */
    public array $expectedSlotVersions = [];

    public ?int $expectedHostVersion = null;

    public function hasDatabaseTransactions(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $resourceClass = static::$resource;
        $region = is_a($resourceClass, FlexResource::class, true)
            ? $resourceClass::slotRegion()
            : null;
        $entityType = is_a($resourceClass, FlexResource::class, true)
            ? $resourceClass::entityType()
            : strtolower(class_basename($record));

        if ($region === null || ! app()->bound(FormSlotCoordinator::class) || ! app()->bound(ExecutionContext::class)) {
            $slots = $data['slots'] ?? null;
            unset($data['slots']);
            $updated = parent::handleRecordUpdate($record, $data);
            if ($slots !== null) {
                // Inertly ignored when no slot coordinator/context is mounted.
            }

            return $updated;
        }

        $coordinator = app(FormSlotCoordinator::class);
        $ctx = app(ExecutionContext::class);
        $entityId = (string) $record->getKey();
        $slotContext = new SlotContext(
            slotId: $region,
            entityType: $entityType,
            entityId: $entityId,
            executionContext: $ctx,
            hostConnection: $record->getConnectionName(),
            locale: $ctx->locale,
            hostData: $data,
        );

        $result = $coordinator->persistTransactionally(
            connection: $record->getConnection(),
            regions: $region,
            baseContext: $slotContext,
            formData: $data,
            persistHost: function (array $hostData) use ($record): Model {
                if ($this->expectedHostVersion !== null && array_key_exists('lock_version', $record->getAttributes())) {
                    $fresh = $record->getConnection()
                        ->table($record->getTable())
                        ->where($record->getKeyName(), $record->getKey())
                        ->lockForUpdate()
                        ->value('lock_version');
                    $actual = is_numeric($fresh) ? (int) $fresh : null;
                    if ($actual !== $this->expectedHostVersion) {
                        throw SlotVersionConflictException::forHost($this->expectedHostVersion, $actual);
                    }
                    $hostData['lock_version'] = $this->expectedHostVersion + 1;
                }

                $updated = parent::handleRecordUpdate($record, $hostData);
                if ($this->expectedHostVersion !== null) {
                    $this->expectedHostVersion++;
                }

                return $updated;
            },
            expectedSlotVersions: $this->expectedSlotVersions,
        );

        $hostResult = $result['hostResult'];

        return $hostResult instanceof Model ? $hostResult : $record;
    }

    protected function afterDelete(): void
    {
        if (! app()->bound(FormSlotCoordinator::class) || ! app()->bound(ExecutionContext::class)) {
            return;
        }

        $record = $this->getRecord();
        $resourceClass = static::$resource;
        $entityType = is_a($resourceClass, FlexResource::class, true)
            ? $resourceClass::entityType()
            : strtolower(class_basename($record));

        app(FormSlotCoordinator::class)->notifyDeleted(
            entityType: $entityType,
            entityId: (string) $record->getKey(),
            ctx: app(ExecutionContext::class),
        );
    }
}
