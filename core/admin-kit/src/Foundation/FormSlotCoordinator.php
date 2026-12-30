<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use FlexCMS\AdminKit\Events\EntityDeleted;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Contracts\FormSlotHandler;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Panels\Data\SlotState;
use FlexCMS\Panels\Enums\SlotConsistency;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use FlexCMS\Panels\Registries\SlotRegistry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Orchestrates hydration, transactional persistence (`Atomic|Outbox`), optimistic lock
 * attribution (`host` / `slot:<id>`), and `EntityDeleted` dispatch for `FormSlotHandler` extensions.
 */
final class FormSlotCoordinator
{
    public function __construct(
        private readonly SlotRegistry $slots,
        private readonly ?Container $container = null,
        private readonly ?Dispatcher $events = null,
    ) {}

    public function registry(): SlotRegistry
    {
        return $this->slots;
    }

    /**
     * @return list<SlotContribution>
     */
    public function slotsFor(string $region, ?string $panelId = null): array
    {
        return $this->slots->slotsFor($region, 'filament');
    }

    /**
     * @param  list<string>  $regions
     * @return list<SlotContribution>
     */
    public function slotsForRegions(array $regions): array
    {
        $byKey = [];
        foreach ($regions as $region) {
            foreach ($this->slots->slotsFor($region, 'filament') as $contribution) {
                $byKey[$contribution->slotKey()] = $contribution;
            }
        }
        $merged = array_values($byKey);
        usort($merged, static function (SlotContribution $a, SlotContribution $b): int {
            $byPriority = $b->priority <=> $a->priority;

            return $byPriority !== 0 ? $byPriority : strcmp($a->slotKey(), $b->slotKey());
        });

        return $merged;
    }

    /**
     * Hydrates all registered `FormSlotHandler` contributions for the given region(s).
     *
     * @param  string|list<string>  $regions
     * @return array{
     *     contributions: list<SlotContribution>,
     *     schemas: array<string, list<mixed>>,
     *     states: array<string, SlotState>,
     * }
     */
    public function hydrateAll(string|array $regions, SlotContext $baseContext): array
    {
        $contributions = is_array($regions)
            ? $this->slotsForRegions($regions)
            : $this->slotsFor($regions);

        $schemas = [];
        $states = [];
        foreach ($contributions as $contribution) {
            $handler = $this->slots->resolveHandler($contribution, $this->container);
            if (! $handler instanceof FormSlotHandler) {
                continue;
            }
            $slotKey = $contribution->slotKey();
            $ctx = new SlotContext(
                slotId: $slotKey,
                entityType: $baseContext->entityType,
                entityId: $baseContext->entityId,
                executionContext: $baseContext->executionContext,
                hostConnection: $baseContext->hostConnection,
                locale: $baseContext->locale,
                draftRevision: $baseContext->draftRevision,
                hostData: $baseContext->hostData,
            );
            $schemas[$slotKey] = $handler->schema($ctx);
            $states[$slotKey] = $handler->hydrate($ctx);
        }

        return [
            'contributions' => $contributions,
            'schemas' => $schemas,
            'states' => $states,
        ];
    }

    /**
     * Extracts `slots.*` payloads from `$formData` before calling `$persistHost`,
     * verifies `Atomic` DB-connection compatibility, and runs host + `Atomic` slots
     * inside a single DB transaction. Any `SlotVersionConflictException` rolls back atomically.
     *
     * @param  string|list<string>  $regions
     * @param  array<string, mixed>  $formData
     * @param  callable(array<string, mixed>): mixed  $persistHost
     * @param  array<string, int>  $expectedSlotVersions
     * @param  array<string, string|null>  $slotConnections
     * @param  ?callable(string, int, mixed): int  $resolveExpectedSlotVersion
     * @return array{hostResult: mixed, persistedSlots: list<string>, outboxSlots: list<string>}
     */
    public function persistTransactionally(
        ConnectionInterface $connection,
        string|array $regions,
        SlotContext $baseContext,
        array $formData,
        callable $persistHost,
        array $expectedSlotVersions = [],
        array $slotConnections = [],
        ?callable $resolveExpectedSlotVersion = null,
    ): array {
        $slotPayloads = $this->slots->extractSlotPayloads($formData);
        $contributions = is_array($regions)
            ? $this->slotsForRegions($regions)
            : $this->slotsFor($regions);

        /** @var list<array{slotKey: string, handler: FormSlotHandler, dirty: array<string, mixed>, expectedVersion: int, context: SlotContext}> $atomic */
        $atomic = [];
        /** @var list<array{slotKey: string, handler: FormSlotHandler, dirty: array<string, mixed>, expectedVersion: int, context: SlotContext}> $outbox */
        $outbox = [];

        foreach ($contributions as $contribution) {
            $slotKey = $contribution->slotKey();
            $dirty = $slotPayloads[$slotKey] ?? [];
            if ($dirty === []) {
                continue;
            }
            $handler = $this->slots->resolveHandler($contribution, $this->container);
            if (! $handler instanceof FormSlotHandler) {
                continue;
            }

            $slotConn = $slotConnections[$slotKey] ?? $baseContext->hostConnection;
            $this->slots->assertConsistencyCompatible($handler, $baseContext->hostConnection, $slotConn);

            $ctx = new SlotContext(
                slotId: $slotKey,
                entityType: $baseContext->entityType,
                entityId: $baseContext->entityId,
                executionContext: $baseContext->executionContext,
                hostConnection: $baseContext->hostConnection,
                locale: $baseContext->locale,
                draftRevision: $baseContext->draftRevision,
                hostData: $formData,
            );
            $expectedVersion = $expectedSlotVersions[$slotKey] ?? $contribution->version;

            $item = [
                'slotKey' => $slotKey,
                'handler' => $handler,
                'dirty' => $dirty,
                'expectedVersion' => $expectedVersion,
                'context' => $ctx,
            ];

            if ($handler->consistency() === SlotConsistency::Atomic) {
                $atomic[] = $item;
            } else {
                $outbox[] = $item;
            }
        }

        $persistedSlots = [];
        /** @var mixed $hostResult */
        $hostResult = $connection->transaction(static function () use ($persistHost, $formData, $atomic, &$persistedSlots, $resolveExpectedSlotVersion): mixed {
            $result = $persistHost($formData);
            foreach ($atomic as $entry) {
                $expectedVersion = $resolveExpectedSlotVersion !== null
                    ? $resolveExpectedSlotVersion($entry['slotKey'], $entry['expectedVersion'], $result)
                    : $entry['expectedVersion'];
                try {
                    $entry['handler']->persist($entry['context'], $entry['dirty'], $expectedVersion);
                } catch (SlotVersionConflictException $e) {
                    throw $e;
                }
                $persistedSlots[] = $entry['slotKey'];
            }

            return $result;
        });

        $outboxSlots = [];
        foreach ($outbox as $entry) {
            $entry['handler']->persist($entry['context'], $entry['dirty'], $entry['expectedVersion']);
            $outboxSlots[] = $entry['slotKey'];
        }

        return [
            'hostResult' => $hostResult,
            'persistedSlots' => $persistedSlots,
            'outboxSlots' => $outboxSlots,
        ];
    }

    public function notifyDeleted(
        string $entityType,
        string $entityId,
        ExecutionContext $ctx,
        ?string $locale = null,
    ): EntityDeleted {
        $event = new EntityDeleted(
            entityType: $entityType,
            entityId: $entityId,
            executionContext: $ctx,
            locale: $locale,
        );
        $this->events?->dispatch($event);

        return $event;
    }
}
