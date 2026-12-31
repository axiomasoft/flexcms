<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\AdminKit\Foundation\FormSlotCoordinator;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Data\SlotState;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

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

    /** @return list<SlotContribution> */
    public function mountedSlots(): array
    {
        if (! app()->bound(FormSlotCoordinator::class)) {
            return [];
        }

        return app(FormSlotCoordinator::class)->slotsForRegions(self::SLOT_REGIONS);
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
        if (! app()->bound(FormSlotCoordinator::class)) {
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

        return app(FormSlotCoordinator::class)->hydrateAll(self::SLOT_REGIONS, $slotContext);
    }

    public function hydrate(EditPage $page, ExecutionContext $scope): void
    {
        if (! app()->bound(FormSlotCoordinator::class)) {
            return;
        }
        $coordinator = app(FormSlotCoordinator::class);
        if ($coordinator->slotsForRegions(self::SLOT_REGIONS) === []) {
            return;
        }
        $hydrated = $this->hydrateForDocument($scope, $page->nodeId, $page->locale);
        $page->slotValues = [];
        $page->slotVersions = [];
        $page->dirtySlotValues = [];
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
        if (! app()->bound(FormSlotCoordinator::class)) {
            unset($formData['slots']);

            return [
                'hostResult' => $persistHost($formData),
                'persistedSlots' => [],
                'outboxSlots' => [],
            ];
        }

        $rawConnectionName = method_exists($connection, 'getName') ? $connection->getName() : null;
        $slotContext = new SlotContext(
            slotId: self::SLOT_REGION,
            entityType: 'content.document',
            entityId: $nodeId,
            executionContext: $ctx,
            hostConnection: is_string($rawConnectionName) ? $rawConnectionName : null,
            locale: $locale,
            hostData: $formData,
        );

        return app(FormSlotCoordinator::class)->persistTransactionally(
            connection: $connection,
            regions: self::SLOT_REGIONS,
            baseContext: $slotContext,
            formData: $formData,
            persistHost: $persistHost,
            expectedSlotVersions: $expectedSlotVersions,
        );
    }

    /**
     * Persists EditPage host state and any dirty slots atomically, rolling back
     * in-memory reactive state if slot persistence throws after the host save.
     *
     * @param  callable(): void  $saveHost
     * @param  callable(): void  $reloadPersistedDraft
     */
    public function persistPageSave(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        callable $saveHost,
        callable $reloadPersistedDraft,
    ): void {
        $preHostDraftVersion = $page->form instanceof FormState ? $page->form->expectedVersion : 0;

        if ($page->dirtySlotValues === [] || ! app()->bound(FormSlotCoordinator::class)) {
            $saveHost();
            if ($page->status === 'accepted') {
                $this->hydrate($page, $scope);
            }

            return;
        }

        $snapshot = $page->captureSaveSnapshot();
        $dirty = $page->dirtySlotValues;
        $coordinator = app(FormSlotCoordinator::class);
        $hostContentException = false;
        $postHostDraftVersion = $preHostDraftVersion;

        try {
            $coordinator->persistTransactionally(
                connection: DB::connection(),
                regions: self::SLOT_REGIONS,
                baseContext: new SlotContext(
                    slotId: self::SLOT_REGION,
                    entityType: 'content.document',
                    entityId: $page->nodeId,
                    executionContext: $scope,
                    hostConnection: DB::connection()->getName(),
                    locale: $page->locale,
                ),
                formData: ['slots' => $dirty],
                persistHost: static function () use ($page, $saveHost, &$hostContentException, &$postHostDraftVersion): int {
                    try {
                        $saveHost();
                    } catch (ContentException $e) {
                        $hostContentException = true;
                        throw $e;
                    }

                    $postHostDraftVersion = $page->form instanceof FormState ? $page->form->expectedVersion : $postHostDraftVersion;

                    return $postHostDraftVersion;
                },
                expectedSlotVersions: $page->slotVersions,
                resolveExpectedSlotVersion: static function (string $slotKey, int $expectedVersion, mixed $hostResult) use ($preHostDraftVersion): int {
                    if ($slotKey === 'seo'
                        && is_int($hostResult)
                        && $hostResult !== $preHostDraftVersion
                        && $expectedVersion === $preHostDraftVersion
                    ) {
                        return $hostResult;
                    }

                    return $expectedVersion;
                },
            );
        } catch (Throwable $e) {
            if (! $hostContentException) {
                $page->restoreSaveSnapshot($snapshot);
            }
            throw $e;
        }

        $page->dirtySlotValues = [];
        $reloadPersistedDraft();
        $this->hydrate($page, $scope);
    }
}
