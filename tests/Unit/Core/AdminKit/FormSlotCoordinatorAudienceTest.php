<?php

declare(strict_types=1);

namespace Tests\Unit\Core\AdminKit;

use Closure;
use Flex\AdminKit\Foundation\FormSlotCoordinator;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Panels\Contracts\FormSlotHandler;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Data\SlotState;
use Flex\Panels\Enums\SlotConsistency;
use Flex\Panels\Registries\SlotRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class FormSlotCoordinatorAudienceTest extends TestCase
{
    private const string REGION = 'content.document.form.tabs';

    public function test_slot_permission_gates_hydration_and_persistence(): void
    {
        $handler = new RecordingSlotHandler;
        $slots = (new SlotRegistry)
            ->register(new SlotContribution(slot: self::REGION, component: 'Reviews', permission: 'reviews.edit', id: 'reviews'))
            ->registerHandler('reviews', $handler);
        $payload = ['slots' => ['reviews' => ['rating' => 5]]];

        $denied = new FormSlotCoordinator($slots, permissionChecker: static fn (string $permission): bool => false);
        self::assertSame([], $denied->hydrateAll(self::REGION, self::slotContext())['states']);

        $hostSaved = false;
        try {
            $denied->persistTransactionally(self::connection(), self::REGION, self::slotContext(), $payload, static function () use (&$hostSaved): bool {
                return $hostSaved = true;
            });
            self::fail('A payload for a forbidden slot must be refused.');
        } catch (AuthorizationException $e) {
            self::assertStringContainsString('reviews.edit', $e->getMessage());
        }
        self::assertFalse($hostSaved);
        self::assertSame([], $handler->persisted);

        $allowed = new FormSlotCoordinator($slots, permissionChecker: static fn (string $permission): bool => $permission === 'reviews.edit');
        self::assertArrayHasKey('reviews', $allowed->hydrateAll([self::REGION], self::slotContext())['states']);
        $result = $allowed->persistTransactionally(self::connection(), [self::REGION], self::slotContext(), $payload, static fn (): bool => true);
        self::assertSame(['reviews'], $result['persistedSlots']);
        self::assertSame([['rating' => 5]], $handler->persisted);
    }

    private static function connection(): ConnectionInterface
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('transaction')->willReturnCallback(static fn (Closure $work): mixed => $work());

        return $connection;
    }

    private static function slotContext(): SlotContext
    {
        return new SlotContext(
            slotId: self::REGION,
            entityType: 'content.document',
            entityId: 'doc-1',
            executionContext: new ExecutionContext(
                installationId: 'inst-1',
                tenantId: 'tenant-1',
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension('tenant-1', 'site', 'site-a'),
                locale: 'en',
                channel: 'admin',
                restoreEpoch: str_repeat('a', 64),
                appId: 'app-cms',
            ),
        );
    }
}

final class RecordingSlotHandler implements FormSlotHandler
{
    /** @var list<array<string, mixed>> */
    public array $persisted = [];

    /** @return list<mixed> */
    public function schema(SlotContext $context): array
    {
        return [];
    }

    public function hydrate(SlotContext $context): SlotState
    {
        return new SlotState(data: [], version: 1);
    }

    /** @param array<string, mixed> $dirty */
    public function persist(SlotContext $context, array $dirty, int $expectedVersion): void
    {
        $this->persisted[] = $dirty;
    }

    public function consistency(): SlotConsistency
    {
        return SlotConsistency::Atomic;
    }
}
