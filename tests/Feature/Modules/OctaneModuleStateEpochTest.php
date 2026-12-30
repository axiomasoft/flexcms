<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use FlexCMS\Foundation\Modules\Lifecycle\InMemoryModuleStateStore;
use FlexCMS\Foundation\Modules\Middleware\EnsureModuleActive;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class OctaneModuleStateEpochTest extends TestCase
{
    public function test_middleware_immediately_reflects_state_epoch_changes_over_500_requests(): void
    {
        $store = new InMemoryModuleStateStore(['flexcms/forms' => 'enabled'], initialEpoch: 1);
        $middleware = new EnsureModuleActive($store);
        $next = static fn (Request $request): Response => new Response('ok', Response::HTTP_OK);

        $enabled = true;
        $lastEpoch = 1;

        for ($i = 1; $i <= 500; $i++) {
            if ($i % 50 === 0) {
                $enabled = ! $enabled;
                $lastEpoch = $store->setModuleState('flexcms/forms', $enabled ? 'enabled' : 'disabled');
            }
            if ($i === 325) {
                $lastEpoch = $store->setModuleState('flexcms/forms', 'degraded');
            }

            $response = $middleware->handle(Request::create('/forms'), $next, 'flexcms/forms');
            self::assertSame($lastEpoch, $middleware->cachedEpoch(), "Worker epoch drifted at request #{$i}.");

            if ($i >= 325 && $i < 350) {
                self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode(), "Expected 503 for degraded module at request #{$i}.");
            } else {
                $expectedStatus = $enabled ? Response::HTTP_OK : Response::HTTP_NOT_FOUND;
                self::assertSame($expectedStatus, $response->getStatusCode(), "Stale module state observed at request #{$i}.");
            }
        }
    }
}
