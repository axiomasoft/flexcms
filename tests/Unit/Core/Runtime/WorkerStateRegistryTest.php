<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Runtime\WorkerRuntimeKind;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkerStateRegistryTest extends TestCase
{
    public function test_deduplicates_services_runs_in_order_and_isolates_exceptions(): void
    {
        $log = [];

        $first = new class($log) implements Resettable
        {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function reset(): void
            {
                $this->log[] = 'first';
            }
        };

        $failing = new class($log) implements Resettable
        {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function reset(): void
            {
                $this->log[] = 'failing';
                throw new RuntimeException('boom');
            }
        };

        $third = new class($log) implements Resettable
        {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function reset(): void
            {
                $this->log[] = 'third';
            }
        };

        $registry = new WorkerStateRegistry;
        $registry
            ->register($first, 'first')
            ->register($first, 'first-duplicate')
            ->register($failing, 'failing')
            ->register($third, 'third')
            ->registerCallback('cb', function () use (&$log): void {
                $log[] = 'cb';
            });

        self::assertSame(4, $registry->count());
        self::assertSame(['first', 'failing', 'third', 'cb'], $registry->registeredNames());

        $report = $registry->resetAll('test_phase', WorkerRuntimeKind::Octane);

        self::assertSame(['first', 'failing', 'third', 'cb'], $log);
        self::assertSame(WorkerRuntimeKind::Octane, $report->runtime);
        self::assertSame('test_phase', $report->phase);
        self::assertSame(3, $report->resetCount);
        self::assertFalse($report->isClean());
        self::assertSame(['failing: boom'], $report->errors);
        self::assertGreaterThanOrEqual(0.0, $report->durationMs);

        $registry->unregister($failing);
        self::assertSame(3, $registry->count());

        $cleanReport = $registry->resetAll('retry', WorkerRuntimeKind::FrankenPhp);
        self::assertTrue($cleanReport->isClean());
        self::assertSame(3, $cleanReport->resetCount);
    }

    public function test_worker_runtime_kind_flags(): void
    {
        self::assertTrue(WorkerRuntimeKind::Octane->isLongRunning());
        self::assertTrue(WorkerRuntimeKind::FrankenPhp->isLongRunning());
        self::assertTrue(WorkerRuntimeKind::RoadRunner->isLongRunning());
        self::assertTrue(WorkerRuntimeKind::Swoole->isLongRunning());
        self::assertFalse(WorkerRuntimeKind::Fpm->isLongRunning());
        self::assertFalse(WorkerRuntimeKind::Cli->isLongRunning());
        self::assertFalse(WorkerRuntimeKind::Unknown->isLongRunning());
        self::assertSame(WorkerRuntimeKind::Octane, WorkerRuntimeKind::detect(isOctaneBound: true));
    }

    public function test_ephemeral_resettable_instances_are_garbage_collected_and_never_leak(): void
    {
        $registry = new WorkerStateRegistry;

        for ($i = 0; $i < 250; $i++) {
            $ephemeral = new class implements Resettable
            {
                public function reset(): void {}
            };
            $registry->register($ephemeral);
            unset($ephemeral);
        }

        gc_collect_cycles();

        self::assertSame(0, $registry->count());
        self::assertSame([], $registry->registeredNames());
    }
}
