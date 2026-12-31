<?php

declare(strict_types=1);

namespace Flex\Runtime\Http;

use Closure;
use Flex\Runtime\Fpm\ChildHygienePoisonException;
use Flex\Runtime\Fpm\FpmChildHygieneGuard;
use Flex\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

final readonly class ContextRequestBoundaryMiddleware
{
    private FpmChildHygieneGuard $hygieneGuard;

    /**
     * @var (Closure(): array{
     *     connections: array<int|string, object>,
     *     redis: array<int|string, object|array<string, mixed>>,
     *     hasUnscopedCache: callable(): bool
     * })|null
     */
    private ?Closure $hygieneSnapshotProvider;

    /** @var Closure(ChildHygienePoisonException): never */
    private Closure $poisonTerminator;

    /**
     * @param (Closure(): array{
     *     connections: array<int|string, object>,
     *     redis: array<int|string, object|array<string, mixed>>,
     *     hasUnscopedCache: callable(): bool
     * })|null $hygieneSnapshotProvider
     * @param  (Closure(ChildHygienePoisonException): never)|null  $poisonTerminator
     */
    public function __construct(
        private ContextRequestBoundary $boundary,
        private string $problemTypePrefix = 'urn:app:error:',
        ?FpmChildHygieneGuard $hygieneGuard = null,
        ?Closure $hygieneSnapshotProvider = null,
        ?Closure $poisonTerminator = null,
    ) {
        // Always instantiate FpmChildHygieneGuard (fail-closed) so exit hygiene is enforced
        // and ChildHygienePoisonException is guaranteed declared before any catch block executes.
        $this->hygieneGuard = $hygieneGuard ?? new FpmChildHygieneGuard;
        $this->hygieneSnapshotProvider = $hygieneSnapshotProvider;
        $this->poisonTerminator = $poisonTerminator ?? static function (ChildHygienePoisonException $failure) use ($boundary): never {
            self::terminatePoisonedChild($boundary, $failure);
        };
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $this->dispatch($request, $next, send: false);
        if (! $response instanceof Response) {
            throw new LogicException('Expected Response from synchronous HTTP boundary.');
        }

        return $response;
    }

    /**
     * Executes streaming/download responses while the tenant frame stays active via ContextRequestBoundary::send(),
     * routing any ChildHygienePoisonException (including post-stream cleanup leaks) straight to fail-stop termination.
     *
     * @param  Closure(Request): Response  $next
     * @param  (Closure(Request, Response): void)|null  $onTerminate
     */
    public function send(Request $request, Closure $next, ?Closure $onTerminate = null): void
    {
        $this->dispatch($request, $next, send: true, onTerminate: $onTerminate);
    }

    /**
     * @param  Closure(Request): Response  $next
     * @param  (Closure(Request, Response): void)|null  $onTerminate
     */
    private function dispatch(
        Request $request,
        Closure $next,
        bool $send,
        ?Closure $onTerminate = null,
    ): ?Response {
        if (
            in_array($request->getPathInfo(), ['/up', '/ready'], true)
            && in_array($request->method(), ['GET', 'HEAD'], true)
        ) {
            $response = $next($request);
            if ($send) {
                $response->send();
                if ($onTerminate !== null) {
                    $onTerminate($request, $response);
                }

                return null;
            }

            return $response;
        }

        $pipeline = new class($next, $onTerminate) implements Kernel
        {
            /**
             * @param  Closure(Request): Response  $next
             * @param  (Closure(Request, Response): void)|null  $onTerminate
             */
            public function __construct(
                private readonly Closure $next,
                private readonly ?Closure $onTerminate,
            ) {}

            public function handle($request): Response
            {
                $httpRequest = $request instanceof Request ? $request : Request::createFromBase($request);

                return ($this->next)($httpRequest);
            }

            public function bootstrap(): void {}

            public function terminate($request, $response): void
            {
                if ($this->onTerminate !== null && $request instanceof Request) {
                    ($this->onTerminate)($request, $response);
                }
            }

            public function getApplication(): never
            {
                throw new LogicException('The HTTP pipeline already has an application.');
            }
        };

        $this->hygieneGuard->beginRequest();

        try {
            if ($send) {
                $this->boundary->send($request, $pipeline);
                $this->assertChildHygieneClean();

                return null;
            }

            // Synchronous execution inside TenantRuntime::run(): returns the REAL Response
            // to outer middleware (CORS, OTel, security headers, HTTP tests).
            $response = $this->boundary->handle($request, $pipeline);
            $this->assertChildHygieneClean();

            return $response;
        } catch (ChildHygienePoisonException $failure) {
            // Must execute BEFORE TenantFailure and general Throwable handling: physically kills FPM child.
            ($this->poisonTerminator)($failure);
        } catch (RuntimePoisoned|FrameLeak|ContextRestoreFailed $failure) {
            $app = $this->extractBoundaryContainer();
            if ($app instanceof Container) {
                try {
                    $this->hygieneGuard->resetFrameworkState($app);
                } catch (Throwable) {
                    // Best-effort framework cleanup while fatal runtime poison is already propagating.
                }
            }
            $this->hygieneGuard->cleanupRequestArtifactsOnly();
            throw $failure;
        } catch (TenantFailure $failure) {
            try {
                $this->assertChildHygieneClean();
            } catch (ChildHygienePoisonException $poison) {
                ($this->poisonTerminator)($poison);
            }

            $problem = self::renderTenancyFailure($failure, $request, $this->problemTypePrefix);
            if ($problem !== null) {
                if ($send) {
                    $problem->send();

                    return null;
                }

                return $problem;
            }

            // Raised by ContextRequestBoundary::handle() if a controller attempts to return
            // an unmanaged StreamedResponse/BinaryFileResponse that would escape the tenant frame.
            $streamingProblem = self::problem(
                $request,
                $this->problemTypePrefix,
                'streaming_response_requires_detached_transfer',
                'Streaming response not permitted inside tenant frame',
                500,
                'Streaming downloads must release the tenant frame via presigned redirect or X-Accel-Redirect.',
                retryable: false,
            );
            if ($send) {
                $streamingProblem->send();

                return null;
            }

            return $streamingProblem;
        } catch (Throwable $failure) {
            try {
                $this->assertChildHygieneClean();
            } catch (ChildHygienePoisonException $poison) {
                ($this->poisonTerminator)($poison);
            }

            throw $failure;
        }
    }

    /**
     * @throws ChildHygienePoisonException
     */
    private function assertChildHygieneClean(): void
    {
        $app = $this->extractBoundaryContainer();

        if ($this->hygieneSnapshotProvider !== null) {
            $snapshot = ($this->hygieneSnapshotProvider)();
            $connections = $snapshot['connections'];
            $redisClients = $snapshot['redis'];
            $hasUnscopedCache = $snapshot['hasUnscopedCache'];
        } else {
            /** @var array<int|string, object> $connections */
            $connections = [];
            /** @var array<int|string, object|array<string, mixed>> $redisClients */
            $redisClients = [];

            if ($app instanceof Container) {
                if ($app->resolved(DatabaseManager::class)) {
                    $connections = $app->make(DatabaseManager::class)->getConnections();
                } elseif ($app->resolved('db')) {
                    $connections = $app->make('db')->getConnections();
                }

                if ($app->resolved('redis')) {
                    $resolvedRedis = $app->make('redis')->connections();
                    foreach ($resolvedRedis as $k => $v) {
                        if (is_object($v)) {
                            $redisClients[$k] = $v;
                        }
                    }
                }
            }

            $allowedPrefixes = [];
            if (function_exists('config')) {
                $rawPrefixes = config('runtime.apcu_allowed_prefixes', []);
                if (is_array($rawPrefixes)) {
                    foreach ($rawPrefixes as $prefix) {
                        if (is_string($prefix) && $prefix !== '') {
                            $allowedPrefixes[] = $prefix;
                        }
                    }
                }
            }
            $hasUnscopedCache = static fn (): bool => FpmChildHygieneGuard::detectUnscopedApcuEntries($allowedPrefixes);
        }

        $frameworkResetError = null;
        if ($app instanceof Container) {
            try {
                $this->hygieneGuard->resetFrameworkState($app);
            } catch (Throwable $resetError) {
                $frameworkResetError = $resetError;
            }
        }

        $this->hygieneGuard->assertCleanExit(
            $connections,
            $redisClients,
            $hasUnscopedCache,
        );

        if ($frameworkResetError !== null) {
            if ($frameworkResetError instanceof ChildHygienePoisonException) {
                throw $frameworkResetError;
            }

            throw new ChildHygienePoisonException(
                'FPM child hygiene framework state reset failed: '.$frameworkResetError->getMessage(),
                ['Framework state reset failed: '.$frameworkResetError->getMessage()],
                $frameworkResetError,
            );
        }
    }

    private function extractBoundaryContainer(): ?Container
    {
        $prop = new ReflectionProperty(ContextRequestBoundary::class, 'app');
        $app = $prop->getValue($this->boundary);

        return $app instanceof Container ? $app : null;
    }

    private static function terminatePoisonedChild(
        ContextRequestBoundary $boundary,
        ChildHygienePoisonException $failure,
    ): never {
        error_log('fpm child hygiene poison pid='.(string) getmypid().' reason='.$failure->getMessage());
        if (in_array(PHP_SAPI, ['fpm-fcgi', 'litespeed', 'apache2handler'], true) && function_exists('posix_kill')) {
            $pid = getmypid();
            if ($pid !== false) {
                posix_kill($pid, 9);
            }
        }
        exit(ChildHygienePoisonException::POISON_EXIT);
    }

    public static function registerExceptionRenderer(
        ExceptionHandler $handler,
        string $problemTypePrefix = 'urn:app:error:',
    ): void {
        if (! ($handler instanceof Handler)) {
            return;
        }

        $handler->renderable(static fn (
            RecoveryGenerationFence|ContextDenied|ScopeRequired|BindingMismatch|StaleIncarnation|StaleRoute|ContextUnavailable $failure,
            Request $request,
        ): ?JsonResponse => self::renderTenancyFailure($failure, $request, $problemTypePrefix));
    }

    public static function renderTenancyFailure(
        Throwable $failure,
        ?Request $request = null,
        string $problemTypePrefix = 'urn:app:error:',
    ): ?JsonResponse {
        return match (true) {
            $failure instanceof RecoveryGenerationFence => self::problem(
                $request,
                $problemTypePrefix,
                'fenced_recovery_generation',
                'Fenced recovery generation',
                503,
                'Tenant database recovery generation is fenced; retry after route refresh.',
                retryable: true,
            ),
            $failure instanceof ContextDenied, $failure instanceof ScopeRequired => self::problem(
                $request,
                $problemTypePrefix,
                'tenant_context_denied',
                'Tenant context denied',
                403,
                'A valid tenant isolation context is required for this request.',
                retryable: false,
            ),
            $failure instanceof BindingMismatch,
            $failure instanceof StaleIncarnation,
            $failure instanceof StaleRoute,
            $failure instanceof ContextUnavailable => self::problem(
                $request,
                $problemTypePrefix,
                'tenant_binding_unavailable',
                'Tenant binding unavailable',
                503,
                'Tenant routing or database binding could not be verified.',
                retryable: true,
            ),
            default => null,
        };
    }

    public static function problem(
        ?Request $request,
        string $typePrefix,
        string $errorCode,
        string $title,
        int $status,
        string $detail,
        bool $retryable,
    ): JsonResponse {
        $traceparent = $request?->header('Traceparent');
        $traceId = is_string($traceparent) && preg_match('/\A00-(?!0{32}-)([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $traceparent, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return new JsonResponse(
            data: [
                'type' => $typePrefix.$errorCode,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
                'error_code' => $errorCode,
                'retryable' => $retryable,
                'trace_id' => $traceId,
            ],
            status: $status,
            headers: [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
