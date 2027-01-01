<?php

declare(strict_types=1);

namespace AzGuard\Changes\Internal;

use AzGuard\Authorization\Internal\ModelSubjectResolver;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use Closure;
use Fiber;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Throwable;
use WeakMap;

/**
 * @internal Scoped actor of changes in the current request or job.
 *
 * Order: the innermost explicit `run()` frame — `null` there means "no actor", not a fallback — then the user of an
 * auth guard of the panel's subjects, then `ActorRef::system('console')` in the console, then null. The actor never
 * replaces the target of a change.
 */
#[Internal]
final class ActingActor
{
    /** @var list<array{actor: ?ActorRef, model: ?Model}> */
    private array $stack = [];

    /** @var WeakMap<object, list<array{actor: ?ActorRef, model: ?Model}>> */
    private WeakMap $fibers;

    public function __construct(private readonly Container $container)
    {
        $this->fibers = new WeakMap;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  ?Model  $model  the model `$actor` was taken from, so a panel with its own subject identity names it that way
     * @return T
     */
    public function run(?ActorRef $actor, Closure $work, ?Model $model = null): mixed
    {
        $stack = $this->frames();
        $this->store([...$stack, ['actor' => $actor, 'model' => $model]]);

        try {
            return $work();
        } finally {
            $this->store($stack);
        }
    }

    public function current(Panel $panel): ?ActorRef
    {
        return $this->resolve($panel)[0];
    }

    /** @return array{?ActorRef, ?Model} the actor and, when it came from an auth guard, its model */
    public function resolve(Panel $panel): array
    {
        [$actor, $model] = $this->resolveWithStatus($panel);

        return [$actor, $model];
    }

    /**
     * Resolves the acting actor along with whether an authenticated user was seen but not accepted by the panel.
     *
     * @return array{?ActorRef, ?Model, bool}
     */
    public function resolveWithStatus(Panel $panel): array
    {
        $frames = $this->frames();

        if ($frames !== []) {
            ['actor' => $actor, 'model' => $model] = $frames[count($frames) - 1];

            if ($model === null) {
                return [$actor, null, false];
            }

            if ($panel->subjectResolver() !== null) {
                try {
                    $subject = $this->container->make(ModelSubjectResolver::class)->resolveSubject($panel, $model);
                } catch (DefinitionException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    if ($panel->accepts($model)) {
                        throw $error;
                    }

                    return [$actor, null, false];
                }

                return [$panel->accepts($subject) ? ActorRef::of($subject->type(), $subject->id()) : $actor, null, false];
            }

            return [$panel->accepts($model) ? ActorRef::of($model->getMorphClass(), ModelKey::of($model)) : $actor, null, false];
        }

        if ($this->container->bound('auth')) {
            $auth = $this->container->make(AuthFactory::class);
            $panelGuards = $panel->guards();
            $hasRequest = $this->container->bound('request');
            $guards = $panelGuards !== [] ? $panelGuards : ($hasRequest ? [null] : []);
            $sawAuthenticated = false;

            foreach ($guards as $guard) {
                $user = $auth->guard($guard)->user();

                if ($user !== null) {
                    $sawAuthenticated = true;
                }

                if (! $user instanceof Model) {
                    continue;
                }

                if ($panel->subjectResolver() !== null) {
                    try {
                        $subject = $this->container->make(ModelSubjectResolver::class)->resolveSubject($panel, $user);
                    } catch (DefinitionException $error) {
                        throw $error;
                    } catch (Throwable) {
                        continue;
                    }

                    if ($panel->accepts($subject)) {
                        return [ActorRef::of($subject->type(), $subject->id()), ModelSubjectResolver::given($panel, $user, $subject), false];
                    }

                    continue;
                }

                if ($panel->accepts($user) && (is_int($user->getKey()) || is_string($user->getKey()))) {
                    return [ActorRef::of($user->getMorphClass(), ModelKey::of($user)), $user, false];
                }
            }

            if ($panelGuards !== [] && ! $sawAuthenticated && $hasRequest && $auth->guard()->user() !== null) {
                $sawAuthenticated = true;
            }

            if ($sawAuthenticated) {
                return [null, null, true];
            }
        }

        if ($this->container instanceof Application && $this->container->runningInConsole()) {
            return [ActorRef::system('console'), null, false];
        }

        return [null, null, false];
    }

    /** @return list<array{actor: ?ActorRef, model: ?Model}> */
    private function frames(): array
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->stack : ($this->fibers[$fiber] ?? []);
    }

    /** @param list<array{actor: ?ActorRef, model: ?Model}> $frames */
    private function store(array $frames): void
    {
        $fiber = Fiber::getCurrent();

        if ($fiber === null) {
            $this->stack = $frames;
        } elseif ($frames === []) {
            unset($this->fibers[$fiber]);
        } else {
            $this->fibers[$fiber] = $frames;
        }
    }
}
