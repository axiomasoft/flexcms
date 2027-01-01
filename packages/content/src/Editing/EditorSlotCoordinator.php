<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\AdminKit\Foundation\FormSlotCoordinator;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Data\SlotState;
use Flex\Panels\Exceptions\SlotVersionConflictException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Coordinates mounted FormSlotHandler regions, hydration, and transactional
 * host + slot persistence (including SEO draft version reconciliation) for
 * the canonical page editor.
 */
final readonly class EditorSlotCoordinator
{
    public const string SLOT_REGION = 'content.document.edit';

    public const string SLOT_FORM_TABS = 'content.document.form.tabs';

    /** @var list<string> */
    public const array SLOT_REGIONS = [
        self::SLOT_REGION,
        self::SLOT_FORM_TABS,
    ];

    public function __construct(private ?FormSlotCoordinator $slots = null) {}

    /** @return list<SlotContribution> */
    public function mountedSlots(): array
    {
        if (! $this->slots instanceof FormSlotCoordinator) {
            return [];
        }

        return $this->slots->slotsForRegions(self::SLOT_REGIONS);
    }

    /**
     * @param  array<string, mixed>  $hostData
     * @return array{
     *     contributions: list<SlotContribution>,
     *     schemas: array<string, list<mixed>>,
     *     states: array<string, SlotState>,
     * }
     */
    public function hydrateForDocument(ExecutionContext $ctx, string $nodeId, string $locale, array $hostData = []): array
    {
        if (! $this->slots instanceof FormSlotCoordinator) {
            return [
                'contributions' => [],
                'schemas' => [],
                'states' => [],
            ];
        }

        $slotContext = new SlotContext(
            slotId: self::SLOT_REGION,
            entityType: 'content.document',
            entityId: $nodeId,
            executionContext: $ctx,
            locale: $locale,
            hostData: $hostData,
        );

        return $this->slots->hydrateAll(self::SLOT_REGIONS, $slotContext);
    }

    public function hydrate(EditPage $page, ExecutionContext $scope): void
    {
        $page->slotValues = [];
        $page->slotVersions = [];
        $page->dirtySlotValues = [];
        // Page and SEO share one draft row. A second read could observe a later writer.
        $form = $page->form;
        $host = $form?->kind === NodeKind::Page
            ? ['pageSeo' => new SlotState($form->seo, $form->expectedVersion)]
            : [];
        $hydrated = $this->hydrateForDocument($scope, $page->nodeId, $page->locale, $host);
        foreach ($hydrated['states'] as $slotKey => $slotState) {
            $page->slotValues[$slotKey] = $slotState->data;
            $page->slotVersions[$slotKey] = $slotState->version;
        }
    }

    /**
     * Persists the host draft and any dirty `Atomic` slots inside a single DB transaction.
     *
     * @param  array<string, mixed>  $formData
     * @param  callable(array<string, mixed>): mixed  $persistHost
     * @param  array<string, int>  $expectedSlotVersions
     * @return array{hostResult: mixed, persistedSlots: list<string>, outboxSlots: list<string>}
     */
    public function persistForDocument(
        ConnectionInterface $connection,
        ExecutionContext $ctx,
        string $nodeId,
        string $locale,
        array $formData,
        callable $persistHost,
        array $expectedSlotVersions = [],
    ): array {
        if (! $this->slots instanceof FormSlotCoordinator) {
            unset($formData['slots']);

            return [
                'hostResult' => $persistHost($formData),
                'persistedSlots' => [],
                'outboxSlots' => [],
            ];
        }

        $slotContext = new SlotContext(
            slotId: self::SLOT_REGION,
            entityType: 'content.document',
            entityId: $nodeId,
            executionContext: $ctx,
            hostConnection: $connection instanceof Connection ? $connection->getName() : null,
            locale: $locale,
            hostData: $formData,
        );

        return $this->slots->persistTransactionally(
            connection: $connection,
            regions: self::SLOT_REGIONS,
            baseContext: $slotContext,
            formData: $formData,
            persistHost: $persistHost,
            expectedSlotVersions: $expectedSlotVersions,
        );
    }

    /**
     * Return the host receipt only after the atomic slots have committed.
     *
     * @param  callable(): ?DraftReceipt  $saveHost
     */
    public function persistPageSave(
        EditPage $page,
        ExecutionContext $scope,
        DocumentRows $rows,
        DraftPatch $patch,
        callable $saveHost,
    ): ?DraftReceipt {
        if ($page->dirtySlotValues === []) {
            return $saveHost();
        }
        $active = array_map(static fn (SlotContribution $slot): string => $slot->slotKey(), $this->mountedSlots());
        if (! $this->slots instanceof FormSlotCoordinator || array_diff(array_keys($page->dirtySlotValues), $active) !== []) {
            throw new ContentException('hidden', 404, 'Editor slots are unavailable.');
        }

        $connection = $rows->db();
        $before = $patch->expectedVersion;
        $slotKey = null;
        if (isset($page->dirtySlotValues['seo'])) {
            $expected = $page->slotVersions['seo'] ?? 0;
            if ($expected !== $before) {
                throw SlotVersionConflictException::forSlot('seo', $expected, $before);
            }
            // SEO writes the same row last. Bind its replay key to both parts of this request.
            $slotKey = 'editor-seo-'.hash('sha256', json_encode([
                $page->editorBinding, $patch->operationKey, $patch->canonicalInputHash(), $page->dirtySlotValues,
            ], JSON_THROW_ON_ERROR));
        }

        $result = $this->slots->persistTransactionally(
            connection: $connection,
            regions: self::SLOT_REGIONS,
            baseContext: new SlotContext(
                slotId: self::SLOT_REGION,
                entityType: 'content.document',
                entityId: $page->nodeId,
                executionContext: $scope,
                hostConnection: $connection instanceof Connection ? $connection->getName() : null,
                locale: $page->locale,
            ),
            formData: ['slots' => $page->dirtySlotValues, 'seoOperationKey' => $slotKey],
            persistHost: static function () use ($saveHost, $slotKey, $rows, $scope, $patch): ?DraftReceipt {
                try {
                    $receipt = $saveHost();
                    // A combined save leaves the slot key on the row. A host-only receipt excludes these slots.
                    if ($slotKey !== null && $receipt?->replayed === true) {
                        throw new ContentException('idempotency_conflict', 409, 'Cannot add SEO to a completed command.');
                    }

                    return $receipt;
                } catch (ContentException $error) {
                    if ($slotKey === null || $error->errorCode !== 'stale_draft') {
                        throw $error;
                    }
                    // SaveDraft already checked the host permissions. The slot still verifies
                    // its own permissions, author and input hash in the same transaction.
                    $rows->lockNode($scope, $patch->nodeId, $patch->expectedDocumentId);
                    $row = $rows->lockDraft($scope, new DocumentKey($scope, $patch->nodeId, $patch->locale));
                    if ($row === null || $row['operation_key'] !== $slotKey || $row['version'] !== $patch->expectedVersion + 2) {
                        throw $error;
                    }

                    return new DraftReceipt(
                        $patch->nodeId, $patch->locale, $row['version'], $row['base_revision'],
                        $patch->operationKey, $patch->canonicalInputHash(), $row['document']->canonicalHash(), true,
                    );
                }
            },
            expectedSlotVersions: $page->slotVersions,
            resolveExpectedSlotVersion: static fn (string $id, int $expected, mixed $receipt): int => $id === 'seo' && $receipt instanceof DraftReceipt
                ? $expected + 1
                : $expected,
        );

        return $result['hostResult'];
    }
}
