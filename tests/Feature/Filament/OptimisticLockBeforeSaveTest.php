<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Flex\Content\Filament\BlockInspector;
use Flex\Content\Filament\EditPage;
use Flex\Content\Filament\Resources\Pages\EditPageRecord;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Context\UnboundContext;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Livewire\Attributes\Locked;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;

final class OptimisticLockBeforeSaveTest extends TestCase
{
    public function test_server_only_save_state_cannot_be_overwritten_by_livewire_actions(): void
    {
        foreach (['restoreSaveSnapshot', 'captureSaveSnapshot', 'resetAfterDiscard', 'clearImpactState'] as $method) {
            self::assertNotContains($method, get_class_methods(EditPage::class));
        }
        foreach (['hydrateSlots', 'persistDraftWithSlots'] as $method) {
            self::assertNotContains($method, get_class_methods(EditPageRecord::class));
        }
        foreach (['saveKey', 'pendingLocalEdits', 'form', 'slotValues', 'dirtySlotValues', 'slotVersions', 'lastReceipt', 'hasUnsavedChanges'] as $name) {
            self::assertNotEmpty((new ReflectionProperty(EditPage::class, $name))->getAttributes(Locked::class), $name);
        }
        self::assertNotContains('assertLockVersion', get_class_methods(EditPageRecord::class));
        self::assertNotEmpty((new ReflectionProperty(EditPageRecord::class, 'expectedLockVersion'))->getAttributes(Locked::class));
    }

    public function test_before_save_halts_with_rollback_and_preserves_entered_form_data(): void
    {
        $page = new EditPageRecord;
        $page->expectedLockVersion = 1;
        $page->data = ['handle' => 'delivery-edited-in-tab-2'];

        $halted = false;
        $rollbackRequested = false;

        $app = new Application(dirname(__DIR__, 3));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->singleton('config', static fn (): Repository => new Repository([
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('k', 32))],
        ]));
        $app->singleton('session', static fn (): object => new class
        {
            /** @return array<mixed> */
            public function get(string $key, mixed $default = null): array
            {
                return is_array($default) ? $default : [];
            }

            public function getId(): string
            {
                return 'test-session-id';
            }

            public function token(): string
            {
                return 'test-csrf-token';
            }

            /** @param array<mixed> $args */
            public function __call(string $name, array $args): null
            {
                return null;
            }
        });
        $app->singleton('session.store', static fn (): object => $app->make('session'));
        $app->singleton(Notification::class, static fn (): Notification => new Notification('conflict'));

        try {
            (new ReflectionMethod($page, 'assertLockVersion'))->invoke($page, 1, 2);
        } catch (Halt $halt) {
            $halted = true;
            $rollbackRequested = $halt->shouldRollbackDatabaseTransaction();
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
        }

        self::assertTrue($halted, 'Expected EditPageRecord::assertLockVersion() to halt on lock_version conflict.');
        self::assertTrue($rollbackRequested, 'Expected halt(true) to request transaction rollback.');
        self::assertTrue($page->lockConflictDetected);
        self::assertSame('delivery-edited-in-tab-2', $page->data['handle']);
        self::assertSame(2, $page->expectedLockVersion);
    }

    public function test_j03_shared_section_layer_ladder_reset_and_500_request_octane_isolation(): void
    {
        // Progression: 4/6 -> 4/8 -> 8/8 using explicit operation = 'reset' (never null).
        $pageA = new BlockInspector;
        $pageA->codeDefaults = ['limit' => 2];
        $pageA->sectionValues = ['limit' => 6];
        $pageA->localOverrides = ['limit' => 4];

        $pageB = new BlockInspector;
        $pageB->codeDefaults = ['limit' => 2];
        $pageB->sectionValues = ['limit' => 6];

        self::assertSame(4, $pageA->layerLadder('limit')['effective']);
        self::assertSame(6, $pageB->layerLadder('limit')['effective']);

        // Update section weekly limit 6 -> 8.
        $pageA->sectionValues = ['limit' => 8];
        $pageB->sectionValues = ['limit' => 8];
        self::assertSame(4, $pageA->layerLadder('limit')['effective']);
        self::assertSame(8, $pageB->layerLadder('limit')['effective']);

        // Reset local override on page A -> explicit op='reset', never null.
        $op = $pageA->resetOverride('limit');
        self::assertSame(['op' => 'reset', 'fieldId' => 'limit'], $op);
        self::assertSame(8, $pageA->layerLadder('limit')['effective']);
        self::assertSame('section', $pageA->layerLadder('limit')['source']);
        self::assertSame(8, $pageB->layerLadder('limit')['effective']);

        // 500 sequential Octane-style requests alternating s1/s2/s3 with exception on s2.
        $holder = new ContextStateHolder;
        $runner = new ExecutionContextRunner($holder);
        $sites = ['s1', 's2', 's3'];
        for ($i = 0; $i < 500; $i++) {
            $siteId = $sites[$i % 3];
            $ctx = new ExecutionContext(
                installationId: '01950000-0000-7000-8000-000000000001',
                tenantId: '01950000-0000-7000-8000-000000000010',
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', $siteId),
                locale: 'ru',
                channel: 'web',
                restoreEpoch: str_repeat('a', 64),
                appId: '01950000-0000-7000-8000-000000000002',
            );
            try {
                $runner->run($ctx, new Purpose('flexcms:web.request'), static function (ExecutionContext $active) use ($siteId): string {
                    if ($siteId === 's2') {
                        throw new \RuntimeException('Simulated s2 failure');
                    }
                    self::assertSame($siteId, $active->scope->scopeId);

                    return $active->scope->scopeId;
                });
            } catch (\RuntimeException) {
                self::assertSame('s2', $siteId);
            }
            self::assertInstanceOf(UnboundContext::class, $holder->current(), 'ExecutionContext leaked after request #'.$i);
        }
    }
}
