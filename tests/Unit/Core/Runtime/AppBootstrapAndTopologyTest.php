<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Runtime\Apps\AppDescriptor;
use FlexCMS\Runtime\Bootstrap\AppBootstrap;
use FlexCMS\Runtime\Bootstrap\AppBootstrapConfig;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Http\ProblemExceptionHandler;
use FlexCMS\Runtime\Topology\TopologyCompiler;
use FlexCMS\Sdk\Attributes\AllowInTransaction;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[AllowInTransaction(reason: 'Unit test fixture for local-only check')]
final class AllowInTxFixtureHandler {}

final class AppBootstrapAndTopologyTest extends TestCase
{
    public function test_topology_policies_and_problem_route_scoping(): void
    {
        $classic = AppBootstrap::policyFor(RuntimeTopology::Classic);
        self::assertSame(500, $classic['pmMaxRequests']);
        self::assertTrue($classic['octaneAllowed']);
        self::assertFalse($classic['strictBackendAffinity']);
        self::assertSame('database', $classic['schedulerLockStore']);
        self::assertSame('api_wire_only', $classic['problemRoutes']);

        $box = AppBootstrap::policyFor(RuntimeTopology::ModularBox);
        self::assertSame(1, $box['pmMaxRequests']);
        self::assertFalse($box['octaneAllowed']);
        self::assertFalse($box['strictBackendAffinity']);
        self::assertSame('database', $box['schedulerLockStore']);
        self::assertSame('api_wire_only', $box['problemRoutes']);

        $dist = AppBootstrap::policyFor(RuntimeTopology::Distributed);
        self::assertSame(1, $dist['pmMaxRequests']);
        self::assertFalse($dist['octaneAllowed']);
        self::assertTrue($dist['strictBackendAffinity']);
        self::assertSame('redis_locks', $dist['schedulerLockStore']);
        self::assertSame('all', $dist['problemRoutes']);

        // Classic/ModularBox render HTML routes normally (not Problem JSON), API/Wire/MCP as Problem JSON.
        self::assertFalse(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/admin/pages'), RuntimeTopology::Classic));
        self::assertFalse(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/news'), RuntimeTopology::ModularBox));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/api/v2/pages'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/internal/v1/orders'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/mcp'), RuntimeTopology::ModularBox));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/admin/pages'), RuntimeTopology::Distributed));
    }

    public function test_app_id_wire_prefix_collision_rejected(): void
    {
        $app = new AppDescriptor(
            appId: '01950000-0000-7000-8000-000000000010',
            slug: 'sales-hub',
            title: 'Sales Hub',
            isolationMode: IsolationMode::Single,
        );
        self::assertSame('sales_hub', $app->wirePrefix());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('collision');
        AppBootstrap::assertNoAppIdCollision(['a-b', 'a_b']);
    }

    public function test_app_bootstrap_config_rejects_distributed_pm_max_requests_above_one(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppBootstrapConfig(
            basePath: dirname(__DIR__, 4),
            appId: 'site',
            topology: RuntimeTopology::Distributed,
            pmMaxRequests: 500,
        );
    }

    public function test_topology_compiler_emits_closure_free_scalar_artifact_and_enforces_local_only_allow_in_tx(): void
    {
        $compiler = new TopologyCompiler;
        $compiled = $compiler->compile(
            topology: RuntimeTopology::Distributed,
            routes: [
                'cms.page.read' => 'local',
                'leads.*' => 'wire:lead-svc',
            ],
            appSlugs: ['site'],
            operationHandlers: [
                'cms.page.read' => AllowInTxFixtureHandler::class,
            ],
            profileRoutes: [
                'classic' => ['cms.page.read' => 'local'],
                'modular-box' => ['cms.page.read' => 'local'],
            ],
        );

        $source = $compiled->toPhpSource();
        self::assertTrue(TopologyCompiler::isClosureFree($source));
        self::assertFalse(TopologyCompiler::isClosureFree('<?php return fn () => 1;'));
        self::assertSame(['lead-svc', 'site'], $compiled->appSlugs);
        self::assertSame(['cms.page.read'], $compiled->allowInTransactionOperations);

        // Reject UUID wire targets.
        try {
            $compiler->compile(RuntimeTopology::Distributed, [
                'leads.submit' => 'wire:01950000-0000-7000-8000-000000000001',
            ]);
            self::fail('Expected InvalidArgumentException for UUID wire target.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        // Reject #[AllowInTransaction] when routed to wire:* in ANY profile.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('local');
        $compiler->compile(
            topology: RuntimeTopology::Classic,
            routes: ['cms.page.read' => 'local'],
            operationHandlers: ['cms.page.read' => AllowInTxFixtureHandler::class],
            profileRoutes: [
                'distributed' => ['cms.page.read' => 'wire:cms-cell'],
            ],
        );
    }

    public function test_execution_context_app_id_and_legacy_scalar_projection_fallback(): void
    {
        $installId = '01950000-0000-7000-8000-000000000001';
        $tenantId = '01950000-0000-7000-8000-000000000010';
        $appId = '01950000-0000-7000-8000-000000000002';

        $ctx = new ExecutionContext(
            installationId: $installId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', $tenantId),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: $appId,
        );
        $proj = $ctx->toScalarProjection();
        self::assertSame($appId, $proj['appId']);
        self::assertTrue($ctx->equals(ExecutionContext::fromScalarProjection($proj)));

        // Legacy projection missing appId falls back to deterministic installation default app UUIDv5.
        unset($proj['appId']);
        $hydrated = ExecutionContext::fromScalarProjection($proj);
        self::assertSame(ExecutionContext::defaultAppIdForInstallation($installId), $hydrated->appId);
        self::assertFalse($ctx->equals($hydrated));
    }
}
