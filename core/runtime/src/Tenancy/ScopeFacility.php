<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use FlexCMS\Runtime\ConnectionHygiene;
use Illuminate\Container\Container;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\IsolationContext;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Data\ResourceDescriptor;

/**
 * Stateless, frame-reentrant Tenant Facility.
 * Stores all per-frame data strictly inside FrameState (ZERO property mutation on $this).
 */
final readonly class ScopeFacility implements Facility
{
    private const string STATE_PREVIOUS = 'previous';

    private const string STATE_CURRENT = 'current';

    /** @param Closure(IsolationContext): void $validateIsolation */
    public function __construct(
        private Container $app,
        private ConnectionHygiene $hygiene,
        private string $activeBindingKey,
        private Closure $validateIsolation,
        private string $databaseCapability = 'tenant:database',
    ) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $previous = $this->app->bound($this->activeBindingKey) ? $this->app->make($this->activeBindingKey) : null;
        $state->put(self::STATE_PREVIOUS, $previous);
        $state->put(self::STATE_CURRENT, null);

        $candidate = $context->candidate();
        if ($candidate->kind !== ContextKind::Active) {
            return;
        }

        $isolation = $candidate->context;
        if (! $isolation instanceof IsolationContext) {
            throw new ContextDenied;
        }
        ($this->validateIsolation)($isolation);

        $access = $context->require(new CapabilityId($this->databaseCapability));
        if (! $access instanceof ResourceDescriptor) {
            throw new ContextDenied;
        }

        $generation = $access->options['recovery_generation'] ?? null;
        $signed = $access->options['signed_route'] ?? null;
        RecoveryGenerationFence::assertMatches(
            $generation,
            is_array($signed) ? ($signed['recovery_generation'] ?? null) : null,
        );

        /** @var string $generation */
        $state->put(self::STATE_CURRENT, new ActiveScopeFrame($isolation, $access, $generation));
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->app->forgetInstance($this->activeBindingKey);
        $current = $state->get(self::STATE_CURRENT);
        if ($current instanceof ActiveScopeFrame) {
            $this->app->instance($this->activeBindingKey, $current);
        }
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        $this->app->forgetInstance($this->activeBindingKey);
        $previous = $state->get(self::STATE_PREVIOUS);
        if ($previous instanceof ActiveScopeFrame) {
            $this->app->instance($this->activeBindingKey, $previous);
        }

        try {
            $this->hygiene->assertIdle();
        } catch (RuntimePoisonedException $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        $active = $this->app->bound($this->activeBindingKey) ? $this->app->make($this->activeBindingKey) : null;
        if ($active !== $state->get(self::STATE_PREVIOUS)) {
            throw new RuntimePoisoned;
        }
    }
}
