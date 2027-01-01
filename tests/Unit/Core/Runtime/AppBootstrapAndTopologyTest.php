<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Runtime\Apps\AppDescriptor;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Bootstrap\AppBootstrapConfig;
use Flex\Runtime\Http\ProblemExceptionHandler;
use Flex\Runtime\Topology\TopologyCompiler;
use Flex\Sdk\Attributes\AllowInTransaction;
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

    public function test_profile_overrides_use_the_same_longest_prefix_rules_as_the_bus(): void
    {
        $compiled = (new TopologyCompiler)->compile(
            RuntimeTopology::Distributed,
            ['*' => 'local', 'cms.*' => 'wire:public-cell', 'cms.page.read' => 'local'],
            profileRoutes: ['distributed' => ['cms.page.*' => 'wire:editor-cell']],
        );
        $resolver = new CompiledTopologyRouteResolver($compiled->routes);
        self::assertSame('local', $resolver->resolve('cms.page.read'));
        self::assertSame('wire:editor-cell', $resolver->resolve('cms.page.draft.save'));
        self::assertSame('wire:public-cell', $resolver->resolve('cms.asset.read'));
        self::assertSame('local', $resolver->resolve('other.action'));
    }

    public function test_empty_profile_cannot_hide_a_wire_fallback_for_transactional_operations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('local');
        (new TopologyCompiler)->compile(
            RuntimeTopology::Distributed,
            ['*' => 'wire:editor-cell'],
            operationHandlers: ['cms.page.read' => AllowInTxFixtureHandler::class],
            profileRoutes: ['distributed' => [], 'classic' => ['*' => 'local'], 'modular-box' => ['*' => 'local']],
        );
    }

    public function test_execution_context_projection_requires_an_explicit_app_id(): void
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

        unset($proj['appId']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('appId');
        ExecutionContext::fromScalarProjection($proj);
    }
}
