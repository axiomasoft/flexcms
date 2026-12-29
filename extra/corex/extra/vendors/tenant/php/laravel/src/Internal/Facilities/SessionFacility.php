<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Session\SessionManager;
use LogicException;
use Packman\Attributes\Internal;
use RuntimeException;
use SessionHandlerInterface;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Enums\ContextKind;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Runtime\ActiveScopeResolver;

/** @internal Live-store handler swap; no singleton originals. */
#[Internal]
final readonly class SessionFacility implements Facility
{
    public function __construct(private SessionManager $sessions, private CacheManager $cache, private Container $app, private FrameworkConfig $config, private SessionGeneration $generation) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        ActiveScopeResolver::clear($this->app);
        $state->put('config', $this->config->get('session'));
        $name = $this->config->get('session.store');
        $state->put('cache', is_string($name) ? $this->config->get('cache.stores.'.$name) : null);
        $handlers = [];
        $attributes = [];
        foreach (FrameworkConfig::stores($this->sessions) as $key => $store) {
            $handlers[$key] = $store->getHandler();
            $attributes[$key] = [$store->all(), $store->getId()];
        }
        $state->put('handlers', $handlers);
        $state->put('attributes', $attributes);
        $previous = $this->generation->scope();
        $scope = null;
        $facet = null;
        $candidate = $context->candidate()->context;
        if ($context->candidate()->kind === ContextKind::Active && $candidate !== null) {
            $facet = ResourceScopeAccess::fromPhase($context);
            // A workspace changes authorization, not the physical session namespace.
            // Identity/profile/binding and trusted routing roots must all remain exact.
            $scope = hash('sha256', json_encode([
                $candidate->mode->value,
                $candidate->identity->namespace,
                $candidate->identity->id,
                $candidate->profile->id,
                $candidate->profile->version,
                $candidate->binding->resourceRef,
                $candidate->binding->incarnation,
                $candidate->binding->routeRevision,
                $facet instanceof ResourceDescriptor ? $facet->route : null,
                $facet->prefix,
                $facet->sessionRoot,
                $this->config->get('session.driver'),
                $name,
            ], JSON_THROW_ON_ERROR));
        }
        $state->put('facet', $facet);
        $state->put('previousScope', $previous);
        $state->put('scope', $scope);
        $state->put('shared', $scope !== null && $scope === $previous);
        $state->put('captured', true);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->generation->advance();
        $scope = $state->get('scope');
        $this->generation->select(is_string($scope) ? $scope : null);
        if ($context->candidate()->kind === ContextKind::Active) {
            $stashed = $state->get('facet');
            $facet = $stashed instanceof ResourceScope ? $stashed : ResourceScopeAccess::fromPhase($context);
            ActiveScopeResolver::stage($this->app, $context->candidate(), $facet);
            $driver = $this->config->get('session.driver');
            if ($driver === 'file') {
                SessionDirectoryGuard::ensurePrivateDirectory($facet->sessionRoot);
                $this->config->set('session.files', $facet->sessionRoot);
            } elseif ($driver === 'redis') {
                $name = $this->config->text('session.store');
                $this->config->set('cache.stores.'.$name.'.prefix', $facet->prefix.'session:');
                $this->config->set('session.prefix', $facet->prefix.'session:');
                $this->cache->forgetDriver($name);
            }
        }
        if ($state->get('shared') !== true) {
            foreach (FrameworkConfig::stores($this->sessions) as $store) {
                $store->flush();
                $store->setId(null);
                $store->setExists(false);
            }
        }
        $this->swap($this->reusableHandlers($state));
    }

    /**
     * @return array<string, SessionHandlerInterface>
     */
    private function reusableHandlers(FrameState $state): array
    {
        if ($state->get('config') !== $this->config->get('session')) {
            return [];
        }

        $name = $this->config->get('session.store');
        if (is_string($name) && $state->get('cache') !== $this->config->get('cache.stores.'.$name)) {
            return [];
        }

        $handlers = $state->get('handlers') ?? [];
        if (! is_array($handlers)) {
            return [];
        }

        $reusable = [];
        foreach ($handlers as $key => $handler) {
            if (! is_string($key) || ! $handler instanceof SessionHandlerInterface) {
                return [];
            }
            $reusable[$key] = $handler;
        }

        return $reusable;
    }

    /** @param array<string, SessionHandlerInterface> $handlers */
    private function swap(array $handlers = []): void
    {
        foreach (FrameworkConfig::stores($this->sessions) as $name => $store) {
            $handler = $handlers[$name] ?? NativeSessionHandlerFactory::create($this->app, $name);
            $this->generation->install($store, $handler);
        }
        // Drivers resolved later are built from the current session config and wrapped by provider.
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        ActiveScopeResolver::clear($this->app);
        if ($state->get('captured') !== true) {
            return;
        }
        $this->generation->advance();
        $previousScope = $state->get('previousScope');
        $this->generation->select(is_string($previousScope) ? $previousScope : null);
        $this->config->set('session', $state->get('config'));
        $name = $this->config->get('session.store');
        if (is_string($name) && $state->get('cache') !== null) {
            $this->config->set('cache.stores.'.$name, $state->get('cache'));
            $this->cache->forgetDriver($name);
        }
        $handlers = $state->get('handlers') ?? [];
        if (! is_array($handlers)) {
            throw new LogicException('Invalid handler snapshot');
        }
        foreach ($handlers as $key => $handler) {
            if (! is_string($key) || ! $handler instanceof SessionHandlerInterface) {
                throw new LogicException('Invalid handler snapshot');
            }
        }
        $this->swap($handlers);
        // Same-resource descendants hand their live attributes/ID back to the
        // parent so StartSession can persist route writes. Guards still rotate.
        if ($state->get('shared') === true) {
            return;
        }
        foreach (FrameworkConfig::stores($this->sessions) as $name => $store) {
            $snapshot = FrameworkConfig::asMap($state->get('attributes') ?? [])[$name] ?? [[], null];
            if (! is_array($snapshot) || count($snapshot) !== 2 || ! array_is_list($snapshot) || ! is_array($snapshot[0]) || (! is_string($snapshot[1]) && $snapshot[1] !== null)) {
                throw new LogicException('Invalid session snapshot');
            }
            [$attributes, $id] = $snapshot;
            $store->flush();
            $store->replace($attributes);
            $store->setId($id);
            $store->setExists(false);
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('captured') !== true) {
            return;
        }
        if ($this->config->get('session') !== $state->get('config')) {
            throw new RuntimeException('session restore mismatch');
        }
        $name = $this->config->get('session.store');
        if (is_string($name) && $state->get('cache') !== null && $this->config->get('cache.stores.'.$name) !== $state->get('cache')) {
            throw new RuntimeException('session cache restore mismatch');
        }
    }
}
