<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use FlexCMS\Foundation\Context\ContextCacheKey;
use FlexCMS\Foundation\Context\ContextStateHolder;
use FlexCMS\Foundation\Context\Exceptions\StaleEpochJobException;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Context\UnboundContext;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

final class OctaneContextLeakTest extends TestCase
{
    public function test_exception_in_request_a_never_leaks_context_to_request_b_or_queue_worker(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $holder = new ContextStateHolder;
        $runner = new ExecutionContextRunner($holder, $capsule->getDatabaseManager());

        $epoch = '0000000000000000000000000000000000000000000000000000000000000001';
        $ctxA = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $epoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $ctxB = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000020',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000020', 'site', '01950000-0000-7000-8000-000000000200'),
            locale: 'en',
            channel: 'admin_ui',
            restoreEpoch: $epoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );

        $purpose = new Purpose('test:http');
        $caught = null;
        try {
            $runner->run($ctxA, $purpose, static function (ExecutionContext $active) use ($ctxA): never {
                self::assertTrue($active->equals($ctxA));
                throw new RuntimeException('Simulated request A failure');
            });
        } catch (RuntimeException $e) {
            $caught = $e->getMessage();
        }
        self::assertSame('Simulated request A failure', $caught);

        // After exception in request A, holder MUST be UnboundContext.
        self::assertInstanceOf(UnboundContext::class, $holder->current());

        // Request B runs cleanly with its own context.
        $observedB = $runner->run($ctxB, $purpose, static function (ExecutionContext $active): string {
            return ContextCacheKey::for($active, 'page:delivery');
        });
        self::assertSame(
            't:01950000-0000-7000-8000-000000000020:s:01950000-0000-7000-8000-000000000200:l:en:c:admin_ui:page:delivery',
            $observedB,
        );
        self::assertInstanceOf(UnboundContext::class, $holder->current());

        // Queue job dehydration/hydration transfers scalar projection and resets to UnboundContext.
        $payload = $runner->dehydrate($ctxA);
        $jobResult = $runner->runQueueJob($payload, $epoch, new Purpose('test:queue'), static function (ExecutionContext $active): string {
            return ContextCacheKey::for($active, 'page:delivery');
        });
        self::assertSame(
            't:01950000-0000-7000-8000-000000000010:s:01950000-0000-7000-8000-000000000100:l:ru:c:web:page:delivery',
            $jobResult,
        );
        self::assertInstanceOf(UnboundContext::class, $holder->current());

        // Stale restoreEpoch job MUST be rejected with stale_epoch_job.
        $staleEpoch = '0000000000000000000000000000000000000000000000000000000000000002';
        try {
            $runner->runQueueJob($payload, $staleEpoch, new Purpose('test:queue'), static fn (): string => 'never');
            self::fail('Expected StaleEpochJobException.');
        } catch (StaleEpochJobException $e) {
            self::assertSame(StaleEpochJobException::ERROR_CODE, StaleEpochJobException::ERROR_CODE);
            self::assertStringContainsString('stale_epoch_job', $e->getMessage());
        }
        self::assertInstanceOf(UnboundContext::class, $holder->current());
    }

    public function test_cache_key_matches_golden_vector_and_forbids_octane_store(): void
    {
        $vectorPath = dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/execution-context.json';
        /** @var array{singleSite: array{installationId: string, tenantId: string, isolationMode: string, scope: array{tenantId: string, scopeType: string, scopeId: string}, locale: string, channel: string, restoreEpoch: string, expectedCacheKey: string}} $vector */
        $vector = json_decode((string) file_get_contents($vectorPath), true, flags: JSON_THROW_ON_ERROR);
        $s = $vector['singleSite'];

        $ctx = new ExecutionContext(
            installationId: $s['installationId'],
            tenantId: $s['tenantId'],
            isolationMode: IsolationMode::from($s['isolationMode']),
            scope: ScopeDimension::fromArray($s['scope']),
            locale: $s['locale'],
            channel: $s['channel'],
            restoreEpoch: $s['restoreEpoch'],
            appId: '01950000-0000-7000-8000-000000000002',
        );

        self::assertSame($s['expectedCacheKey'], ContextCacheKey::for($ctx, 'page:delivery'));

        ContextCacheKey::assertAllowedStore('redis');
        $this->expectException(InvalidArgumentException::class);
        ContextCacheKey::assertAllowedStore('octane');
    }
}
