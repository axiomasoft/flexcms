<?php

declare(strict_types=1);

namespace Tenant\Laravel\Http;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Container\Container as ConcreteContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieJar;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Api;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tenant\Contracts\Runtime\RuntimeGeneration;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Internal\Boundary\ProcessBoundary;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Throwable;

/** Host front-controller boundary. Use send() to include deferred response IO. */
#[Api(since: '1.0')]
final readonly class ContextRequestBoundary
{
    private Purpose $purpose;

    private ProcessBoundary $process;

    /** @var list<Closure(): void> */
    private array $flushCallbacks;

    /**
     * @param  Closure(Request): Selection  $select  Trusted host route/admission.
     * @param  list<Closure(): void>  $flushCallbacks  Host-provided callbacks invoked on every resident-state flush.
     */
    public function __construct(
        private TenantRuntime $runtime,
        private Container $app,
        private Closure $select,
        ?Purpose $purpose = null,
        array $flushCallbacks = [],
    ) {
        $this->purpose = $purpose ?? new Purpose('tenant:http');
        $this->process = new ProcessBoundary($this->runtime);
        $this->flushCallbacks = self::normalizeFlushCallbacks($flushCallbacks);
    }

    public function handle(Request $request, Kernel $kernel): Response
    {
        return $this->dispatch($request, $kernel, false);
    }

    /** Send streaming/download responses while their tenant context remains active. */
    public function send(Request $request, Kernel $kernel): void
    {
        $this->dispatch($request, $kernel, true);
    }

    private function dispatch(Request $request, Kernel $kernel, bool $send): Response
    {
        $this->process->check();
        $baseline = $this->runtime->current();
        $baselineGeneration = $this->currentGeneration();
        $entered = false;
        $this->dropResidentState();
        try {
            // Selection must refuse unknown/untrusted hosts before session or tenant IO.
            $selection = ($this->select)($request);
            $this->assertContext($baseline, $baselineGeneration);
            $this->dropResidentState();
            $entered = true;
            $result = $this->runtime->run($selection, $this->purpose, function () use ($request, $kernel, $send): Response {
                $response = null;
                $expected = $this->runtime->current();
                $expectedGeneration = $this->currentGeneration();
                try {
                    $response = $kernel->handle($request);
                    $this->assertContext($expected, $expectedGeneration);
                    if ($send) {
                        $response->send();
                    } elseif ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
                        // Deferred callbacks or file reads cannot escape this frame.
                        throw new TenantFailure('unsupported_capability');
                    }

                    return $response;
                } finally {
                    try {
                        if ($response !== null) {
                            // Termination must never execute on a route's leaked foreign frame.
                            $this->assertContext($expected, $expectedGeneration);
                            $kernel->terminate($request, $response);
                        }
                    } finally {
                        $this->dropResidentState();
                    }
                }
            });
        } finally {
            try {
                $this->dropResidentState();
            } finally {
                $this->process->check();
                $this->assertContext($baseline, $entered ? null : $baselineGeneration);
            }
        }
        if (! $result instanceof Response) {
            throw new LogicException('Invalid HTTP boundary result');
        }

        return $result;
    }

    private function currentGeneration(): ?int
    {
        return $this->runtime instanceof RuntimeGeneration ? $this->runtime->generation() : null;
    }

    private function assertContext(ContextState $expected, ?int $generation = null): void
    {
        if (! $this->runtime->current()->equals($expected)
            || ($generation !== null && $this->runtime instanceof RuntimeGeneration && $this->runtime->generation() !== $generation)) {
            $this->process->stop();
        }
    }

    private function dropResidentState(): void
    {
        $failure = null;

        try {
            if ($this->isResolved('session')) {
                foreach (FrameworkConfig::stores(FrameworkConfig::service($this->app, 'session', SessionManager::class)) as $store) {
                    $store->flush();
                    $store->setId(null);
                    $store->setExists(false);
                }
            }
            if ($this->isResolved('auth')) {
                FrameworkConfig::service($this->app, 'auth', AuthManager::class)->forgetGuards();
            }
            if ($this->isResolved('cookie')) {
                FrameworkConfig::service($this->app, 'cookie', CookieJar::class)->flushQueuedCookies();
            }
            if ($this->app instanceof ConcreteContainer) {
                $this->app->forgetScopedInstances();
            }
        } catch (Throwable $error) {
            $failure = $error;
        }

        foreach ($this->flushCallbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function isResolved(string $abstract): bool
    {
        if ($this->app instanceof ConcreteContainer) {
            return $this->app->resolved($abstract);
        }

        return $this->app->bound($abstract);
    }

    /**
     * @param  array<mixed>  $callbacks
     * @return list<Closure(): void>
     */
    private static function normalizeFlushCallbacks(array $callbacks): array
    {
        if (! array_is_list($callbacks)) {
            throw new InvalidArgumentException('Flush callbacks must be a list of closures.');
        }

        $normalized = [];
        foreach ($callbacks as $callback) {
            if (! $callback instanceof Closure) {
                throw new InvalidArgumentException('Flush callbacks must be closures.');
            }
            /** @var Closure(): void $callback */
            $normalized[] = $callback;
        }

        return $normalized;
    }
}
