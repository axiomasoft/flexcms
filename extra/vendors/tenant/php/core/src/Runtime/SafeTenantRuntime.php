<?php

declare(strict_types=1);

namespace Tenant\Runtime;

use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Tenant\Composition\CompiledComposition;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\DiagnosticSink;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Contracts\Runtime\RuntimeGeneration;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Enums\ContextKind;
use Tenant\Enums\ObservationKind;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Context\ContextSwitchFailed;
use Tenant\Exceptions\Context\ContextTransitionInProgress;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Runtime\ConcurrentEntry;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\InvalidFrameToken;
use Tenant\Exceptions\Runtime\OpenResource;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Composition\ServiceSlots;
use Tenant\Internal\Runtime\ActivationPhaseContext;
use Tenant\Internal\Runtime\Frame;
use Tenant\Internal\Runtime\FrameRestorer;
use Tenant\Internal\Runtime\ObservationDispatcher;
use Tenant\Internal\Runtime\ParticipantFrameState;
use Tenant\Internal\Runtime\SelectionResolver;
use Throwable;
use WeakMap;

/** Default sequential executor using a started-participant journal, reverse cleanup, and poison boundary. */
#[Api(since: '1.0')]
final class SafeTenantRuntime implements RuntimeGeneration, TenantRuntime
{
    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('Runtime is process local');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Runtime is process local');
    }

    /** @var list<Frame> */
    private array $frames = [];

    private ContextState $published;

    private bool $transition = false;

    private ?TenantFailure $fatal = null;

    private int $generation = 0;

    private int $leases = 0;

    /** @var WeakMap<Facility, bool> Refuse a factory reusing live mutable participants. */
    private readonly WeakMap $usedParticipants;

    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    private readonly ?Fiber $lane;

    private readonly SelectionResolver $selections;

    private readonly ObservationDispatcher $observations;

    private readonly FrameRestorer $restorer;

    /** @var Closure(int): void */
    private readonly Closure $lease;

    private ?GenerationGuard $cachedGuard = null;

    private int $cachedGuardGeneration = -1;

    /** @param list<ObservationSink> $observers */
    public function __construct(
        private readonly ContextResolver $resolver,
        private readonly CompiledComposition $composition,
        array $observers = [],
        ?DiagnosticSink $diagnostics = null,
    ) {
        if ($composition->version !== 1) {
            throw new TenantFailure('incompatible_spi');
        }
        if (isset($composition->services[ServiceSlots::RUNTIME_DEFAULT])) {
            throw new TenantFailure('exclusive_slot_conflict');
        }
        if (isset($composition->services[ServiceSlots::RESOLVER_DEFAULT]) && $composition->services[ServiceSlots::RESOLVER_DEFAULT] !== $resolver) {
            throw new TenantFailure('replacement_incompatible');
        }

        $this->selections = new SelectionResolver($this->resolver, $composition);
        $this->observations = new ObservationDispatcher($observers, $diagnostics);
        $this->restorer = new FrameRestorer($this->selections);
        $this->published = ContextState::missing();
        $this->usedParticipants = new WeakMap;
        $this->lane = Fiber::getCurrent();
        $this->lease = function (int $delta): void {
            if ($delta !== 1 && $delta !== -1) {
                throw new InvalidArgumentException('Lease delta must be 1 or -1');
            }
            if ($this->leases + $delta < 0) {
                throw new LogicException('Lease count underflow');
            }
            $this->leases += $delta;
        };
    }

    private function check(): void
    {
        if ($this->fatal !== null) {
            throw new RuntimePoisoned([$this->fatal]);
        }
        if (Fiber::getCurrent() !== $this->lane) {
            throw new ConcurrentEntry;
        }
        if ($this->transition) {
            throw new ContextTransitionInProgress;
        }
    }

    public function current(): ContextState
    {
        $this->check();

        return $this->published;
    }

    #[Override]
    public function generation(): int
    {
        $this->check();

        return $this->generation;
    }

    /** @internal For guarded adapters; never exposes an unguarded resource. */
    public function guard(): GenerationGuard
    {
        $this->check();
        if ($this->published->kind === ContextKind::Missing) {
            throw new ScopeRequired;
        }
        if ($this->published->kind !== ContextKind::Active) {
            throw new ContextDenied;
        }
        $generation = $this->generation;
        if ($this->cachedGuard !== null && $this->cachedGuardGeneration === $generation) {
            return $this->cachedGuard;
        }

        $this->cachedGuardGeneration = $generation;

        return $this->cachedGuard = new GenerationGuard(function () use ($generation): void {
            $this->check();
            if ($generation !== $this->generation) {
                throw new StaleHandle;
            }
        }, $this->lease);
    }

    public function enter(Selection $selection, Purpose $purpose): FrameToken
    {
        $this->check();
        if ($this->leases !== 0) {
            throw new OpenResource;
        }

        return $this->inTransition(function () use ($selection, $purpose): FrameToken {
            $frame = null;
            $phase = null;
            try {
                $resolved = $this->selections->resolve($selection, $purpose);
                $frame = new Frame($selection, $purpose, $resolved, $this->published);
                $phase = new ActivationPhaseContext($resolved->context, $resolved->facets);
                $bindingVerified = false;
                foreach ($this->composition->participants as $declaration) {
                    if ($declaration->stage === ParticipantStage::Product && ! $bindingVerified) {
                        $this->selections->verifyBinding($selection, $resolved);
                        $bindingVerified = true;
                    }
                    $facility = $declaration->factory->create();
                    if (isset($this->usedParticipants[$facility])) {
                        throw new TenantFailure('replacement_incompatible');
                    }
                    $this->usedParticipants[$facility] = true;
                    $state = new ParticipantFrameState;
                    // Protocol invariant: include the failing participant, even if prepare throws.
                    $frame->started[] = [$facility, $state];
                    $facility->prepare($phase, $state);
                    $facility->activate($phase, $state);
                }
                if (! $bindingVerified) {
                    $this->selections->verifyBinding($selection, $resolved);
                }
                $this->selections->validateExtensions($selection, $phase, $purpose);
                $phase->close();
                $this->frames[] = $frame;
                $this->publish($resolved->context);
            } catch (Throwable $failure) {
                // Candidate capabilities must not survive into compensation or observations.
                $phase?->close();
                try {
                    $this->observations->emit(ObservationKind::ActivationFailed, $frame, null, $failure);
                } finally {
                    if ($frame !== null && $frame->started !== []) {
                        $this->cleanup($frame, $failure, false);
                    }
                }
                throw $failure instanceof TenantFailure ? $failure : new ContextSwitchFailed([$failure]);
            } finally {
                $phase?->close();
            }

            $this->observations->emit(ObservationKind::Entered, $frame, $resolved->context);

            return $frame->token;
        });
    }

    public function restore(FrameToken $token): void
    {
        $this->check();
        $frame = $this->frames[count($this->frames) - 1] ?? null;
        if ($frame === null || $frame->token !== $token) {
            throw new InvalidFrameToken;
        }
        if ($this->leases !== 0) {
            throw new OpenResource;
        }

        $this->inTransition(function () use ($frame): void {
            $this->cleanup($frame, null, true);
        });
    }

    /** Fresh previous lookup never prevents the remaining reverse cleanup attempts. */
    private function cleanup(Frame $frame, ?Throwable $original, bool $pop): void
    {
        $previous = $pop ? ($this->frames[count($this->frames) - 2] ?? null) : ($this->frames[count($this->frames) - 1] ?? null);
        $outcome = $this->restorer->restore($frame, $previous);
        $resolved = $outcome->resolved;
        $failures = $outcome->failures;
        if ($failures !== []) {
            if ($original !== null) {
                array_unshift($failures, $original);
            }
            $this->poison(
                new ContextRestoreFailed($failures),
                $frame,
                [ObservationKind::RestoreFailed, ObservationKind::Poisoned],
            );
        }
        if ($pop) {
            array_pop($this->frames);
        }
        $this->publish($resolved->context ?? $frame->previous);
        $this->observations->emit(ObservationKind::Restored, $frame, $this->published);
    }

    /** @param Closure(ContextState): mixed $callback */
    public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
    {
        $token = $this->enter($selection, $purpose);
        $frame = $this->frames[count($this->frames) - 1] ?? throw new InvalidFrameToken;
        $original = null;
        $result = null;
        try {
            $result = $callback($this->current());
        } catch (Throwable $failure) {
            $original = $failure;
            $this->inTransition(function () use ($frame, $failure): void {
                $this->observations->emit(ObservationKind::CallbackFailed, $frame, $frame->resolved->context, $failure);
            });
        } finally {
            if ($this->fatal !== null) {
                if ($original !== null && $original !== $this->fatal) {
                    $causes = [$original, ...$this->fatal->causes()];
                    throw $this->fatal instanceof FrameLeak
                        ? new FrameLeak($causes)
                        : new ContextRestoreFailed($causes);
                }
                throw $this->fatal;
            }
            $top = $this->frames[count($this->frames) - 1] ?? null;
            if ($top?->token !== $token || $this->leases !== 0) {
                $this->poison(new FrameLeak($original === null ? [] : [$original]), $frame);
            }
            $this->inTransition(function () use ($frame, $original): void {
                $this->cleanup($frame, $original, true);
            });
        }
        if ($original !== null) {
            throw $original;
        }

        return $result;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inTransition(Closure $callback): mixed
    {
        $this->transition = true;
        try {
            return $callback();
        } finally {
            $this->transition = false;
        }
    }

    /** @param list<ObservationKind> $events */
    private function poison(TenantFailure $fatal, Frame $frame, array $events = [ObservationKind::Poisoned]): never
    {
        $this->fatal = $fatal;
        $this->generation++;
        $this->cachedGuard = null;
        $emit = function () use ($events, $frame, $fatal): void {
            foreach ($events as $event) {
                $this->observations->emit($event, $frame, null, $fatal);
            }
        };
        if ($this->transition) {
            $emit();
        } else {
            $this->inTransition($emit);
        }
        throw $fatal;
    }

    private function publish(ContextState $state): void
    {
        $this->published = $state;
        $this->generation++;
        $this->cachedGuard = null;
    }
}
