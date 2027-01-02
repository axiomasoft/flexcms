<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Apps\AppDescriptor;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Http\ProblemExceptionHandler;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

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

        // Classic and ModularBox render HTML routes normally (not Problem JSON), API/Wire/MCP as Problem JSON.
        self::assertFalse(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/admin/pages'), RuntimeTopology::Classic));
        self::assertFalse(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/news'), RuntimeTopology::ModularBox));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/api/v2/pages'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/internal/v1/orders'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/mcp'), RuntimeTopology::ModularBox));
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
