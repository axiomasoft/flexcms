<?php

declare(strict_types=1);

namespace AzGuard;

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Authorization\Internal\ModelSubjectResolver;
use AzGuard\Changes\Internal\ActingActor;
use AzGuard\Concerns\Internal\ScopedPanelAccess;
use AzGuard\Concerns\Subjects\SubjectAccess;
use AzGuard\Context\Internal\ContextIdentity;
use AzGuard\Context\Internal\CurrentContext;
use AzGuard\Context\Internal\RequiredTenant;
use AzGuard\Context\Internal\WithinContext;
use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Contracts\Panels\PanelRegistry;
use AzGuard\Exceptions\Changes\AssignmentScopeNotAcceptedException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\PanelNotResolvedException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Exceptions\Definitions\UnknownPanelException;
use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\CurrentPanel;
use AzGuard\Panels\Internal\PanelRegistry as InternalPanelRegistry;
use AzGuard\Panels\Internal\PanelResolver;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Sources\SourceManager;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\StorageDescriptor;
use AzGuard\Support\ModelKey;
// nosemgrep: azguard.testing-fake-in-runtime -- AzGuard::fake() is the documented test entry point; the fake is built only when a test calls it
use AzGuard\Testing\AzGuardFake;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/**
 * The typed application entry point and the root of the `AzGuard` facade (container alias `azguard`).
 *
 * It keeps no panel state and chooses no panel: each call forwards to the registry, the engine or the panel of the
 * current request. The rule that picks a panel for a check stays in the resolver.
 */
#[Api(since: '1.0')]
final class AzGuard
{
    #[Internal('built by the container')]
    public function __construct(private readonly Application $app) {}

    /**
     * Starts a spy that records the checks and the changes of the application for the assertions of a test. It decides
     * nothing: every check still runs through the real engine. A second call stops the first spy and starts a new one.
     */
    public function fake(): AzGuardFake
    {
        return new AzGuardFake($this->container());
    }

    /**
     * @param  class-string<PanelProvider>  $provider
     */
    public function registerPanel(string $provider): void
    {
        $this->container()->make(PanelRegistry::class)->register($provider);
    }

    /**
     * Replaces a previously registered panel provider sharing the same panel id.
     *
     * @param  class-string<PanelProvider>  $provider
     */
    public function replacePanel(string $provider): void
    {
        $this->container()->make(PanelRegistry::class)->replace($provider);
    }

    /**
     * Adds to one panel on behalf of its provider. An id nobody registered is reported when the panels are compiled.
     *
     * @param  Closure(PanelBuilder): mixed  $callback
     */
    public function configurePanel(string $id, Closure $callback): void
    {
        $this->container()->make(PanelRegistry::class)->configure($id, $callback);
    }

    /**
     * Applies one adjustment to every panel, below each panel's own provider.
     *
     * @param  Closure(PanelBuilder): mixed  $callback
     */
    public function configurePanels(Closure $callback): void
    {
        $this->container()->make(PanelRegistry::class)->configureAll($callback);
    }

    /**
     * @return array<string, Panel> panels by id, in registration order
     */
    public function panels(): array
    {
        return $this->container()->make(PanelRegistry::class)->all();
    }

    /**
     * The panel of the current request, or null when the request has none. This reads the panel; it does not pick one.
     */
    public function currentPanel(): ?Panel
    {
        return $this->container()->make(CurrentPanel::class)->get();
    }

    /**
     * The source factory. Each `make()` returns a new instance.
     */
    public function sources(): SourceManager
    {
        return $this->container()->make(SourceManager::class);
    }

    /**
     * The access to one panel as a whole. The panel is the one registered under the id; nothing else selects it.
     *
     * @throws UnknownPanelException
     */
    public function panel(string $id): PanelAccess
    {
        return new ScopedPanelAccess($this->container()->make(PanelRegistry::class)->get($id));
    }

    /**
     * Lock this panel and run application writes, grant changes and checks in one root transaction.
     * Use the supplied writer connection for application data. A thrown exception rolls back all
     * changes. The callback runs once and checks still apply the normal panel and tenant rules.
     *
     * @template TResult
     *
     * @param  Closure(Connection): TResult  $work
     * @return TResult
     *
     * @throws UnknownPanelException
     * @throws InvalidConfigurationException when the panel has no database writer or its connection is in a transaction
     */
    public function withinAuthorityTransaction(string $panel, Closure $work): mixed
    {
        $container = $this->container();
        $definition = $container->make(PanelRegistry::class)->get($panel);

        return $container->make(Authorizer::class)->withinAuthorityTransaction($definition, $work);
    }

    /**
     * Whether the subject holds the permission. The panel is picked by the rule of the panel resolver from the
     * subject, the permission, `$guard` (the id of a panel) and the panel of the request, as for the model trait.
     *
     * @throws SubjectNotAcceptedException when the subject is not a model or a reference the panel accepts
     */
    public function check(Model|Authenticatable|SubjectRef $subject, string|UnitEnum $permission, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool
    {
        return $this->subjectAccess($subject, $permission, $guard)->hasPermission($permission, $on);
    }

    /**
     * As `check()`, and an `AuthorizationException` when the permission is not held. The exception carries the code of
     * the reason in `response()->code()` and no explanation of the decision.
     *
     * @throws AuthorizationException
     */
    public function authorize(Model|Authenticatable|SubjectRef $subject, string|UnitEnum $permission, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): void
    {
        $decision = $this->subjectAccess($subject, $permission, $guard)->decide($permission, $on);

        if (! $decision->allowed()) {
            Response::deny(code: $decision->reason->value)->authorize();
        }
    }

    /**
     * Runs the callback with the context as the current one of the panel of the request, or of the default panel.
     * The previous context comes back afterwards, also when the callback throws.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws PanelNotResolvedException when the request has no panel and none is the default
     */
    public function withinScope(Model|AssignmentScopeRef $context, Closure $callback): mixed
    {
        $panel = $this->scopePanel() ?? throw new PanelNotResolvedException('No current panel and no default panel: nothing tells which panel the scope belongs to.');
        $context = $context instanceof Model
            ? ContextIdentity::context($panel, $context) ?? throw new AssignmentScopeNotAcceptedException(
                $context::class.' is not an assignment scope type of panel '.$panel->id().'.',
            )
            : $context;
        $container = $this->container();
        $ambient = $container->make(CurrentContext::class)->get($panel)?->tenant;
        $tenant = RequiredTenant::host($panel, null, $ambient) ?? $ambient ?? TenantRef::global();

        return $container->make(WithinContext::class)->run($panel, AccessScope::in($tenant, $context), $callback);
    }

    /**
     * The assignment scope the callback of `withinScope()` runs in, or null outside one.
     */
    public function currentScope(): ?AssignmentScopeRef
    {
        $panel = $this->scopePanel();
        $context = $panel === null ? null : $this->container()->make(CurrentContext::class)->get($panel)?->context;

        return $context === null || $context->isGlobal() ? null : $context;
    }

    /**
     * Runs the callback with the actor of the changes it makes. A string is a system actor with that reason.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws InvalidArgumentException when the string is empty or the actor is not a model
     */
    public function actingAs(Model|Authenticatable|SubjectRef|string $actor, Closure $callback): mixed
    {
        return $this->container()->make(ActingActor::class)->run($this->actorOf($actor), $callback, $actor instanceof Model ? $actor : null);
    }

    /**
     * The storage with the id, as a readonly description: id, connection (null for the default one), table prefix and
     * host key type.
     *
     * @throws InvalidConfigurationException when no storage has the id
     */
    public function storage(string $id = 'default'): StorageDescriptor
    {
        return $this->container()->make(StorageRegistry::class)->descriptor($id);
    }

    /**
     * Every storage, configured and registered, in registration order.
     *
     * @return list<StorageDescriptor>
     */
    public function storages(): array
    {
        return $this->container()->make(StorageRegistry::class)->descriptors();
    }

    /**
     * @throws InvalidIdentityException
     */
    private function actorOf(Model|Authenticatable|SubjectRef|string $actor): ActorRef
    {
        if (is_string($actor)) {
            return trim($actor) === '' ? throw new InvalidArgumentException('A system actor needs a reason: pass a model, a subject reference or a non-empty string.') : ActorRef::system($actor);
        }

        if ($actor instanceof SubjectRef) {
            return ActorRef::of($actor->type(), $actor->id());
        }

        if (! $actor instanceof Model) {
            throw new InvalidArgumentException($actor::class.' is not an Eloquent model: pass a model, a subject reference or a string reason.');
        }

        return ActorRef::of($actor->getMorphClass(), ModelKey::of($actor));
    }

    /**
     * The panel for a check: the one rule of the resolver, so a check by the facade and by the model agree.
     *
     * @throws SubjectNotAcceptedException
     */
    private function subjectAccess(Model|Authenticatable|SubjectRef $subject, string|UnitEnum $permission, ?string $guard): SubjectAccess
    {
        if (! $subject instanceof Model && ! $subject instanceof SubjectRef) {
            [$panel, $ref] = $this->resolveCustomSubject($subject, $permission, $guard);

            return new SubjectAccess($panel, $ref);
        }
        $panel = $this->container()->make(PanelResolver::class)->select($subject, [$permission], [], $guard === null ? [] : [$guard]);

        return new SubjectAccess($panel, $subject);
    }

    /**
     * @return array{Panel, SubjectRef}
     *
     * @throws SubjectNotAcceptedException
     */
    private function resolveCustomSubject(Authenticatable $subject, string|UnitEnum $permission, ?string $guard): array
    {
        $resolver = $this->container()->make(PanelResolver::class);
        $subjects = $this->container()->make(ModelSubjectResolver::class);
        $resolvedPanel = true;

        try {
            $panel = $resolver->select(null, [$permission], [], $guard === null ? [] : [$guard]);
        } catch (PanelNotResolvedException) {
            $panel = $this->scopePanel();
            $resolvedPanel = false;
        }

        if ($panel !== null) {
            $custom = $subjects->custom($panel);

            if ($custom !== null) {
                $ref = $custom->resolve($subject);
                $selected = $resolver->select($ref, [$permission], [], $guard === null ? [] : [$guard]);

                return [$selected, $ref];
            }

            if ($resolvedPanel) {
                throw new SubjectNotAcceptedException(get_debug_type($subject).' is not a subject: pass an Eloquent model or a subject reference.');
            }
        }

        if ($guard === null) {
            foreach ($this->panels() as $candidate) {
                if ($candidate === $panel || $candidate->subjectResolver() === null) {
                    continue;
                }

                $custom = $subjects->custom($candidate);

                if ($custom === null) {
                    continue;
                }

                try {
                    $ref = $custom->resolve($subject);
                } catch (Throwable) {
                    continue;
                }

                if ($candidate->accepts($ref)) {
                    return [$resolver->select($ref, [$permission], [], []), $ref];
                }
            }
        }

        throw new SubjectNotAcceptedException(get_debug_type($subject).' is not a subject: pass an Eloquent model or a subject reference.');
    }

    private function container(): Container
    {
        return InternalPanelRegistry::activeContainer($this->app);
    }

    /** The panel of the request, otherwise the default panel. */
    private function scopePanel(): ?Panel
    {
        $currentPanel = $this->container()->make(CurrentPanel::class);
        $rejected = $currentPanel->rejected();

        if ($rejected !== null) {
            return $this->container()->make(PanelRegistry::class)->get($rejected);
        }

        $current = $currentPanel->get();

        if ($current !== null) {
            return $current;
        }
        foreach ($this->panels() as $panel) {
            if ($panel->isDefault()) {
                return $panel;
            }
        }

        return null;
    }
}
