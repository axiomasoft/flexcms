<?php

declare(strict_types=1);

namespace Flex\Runtime\Tenancy;

use Closure;
use Flex\Runtime\ConnectionHygiene;
use Illuminate\Container\Container;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\IsolationContext;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Data\ResourceDescriptor;

/** Publish an immutable scope only after the Tenant runtime has verified the binding. */
final readonly class ActiveScopeParticipant implements Facility, ParticipantFactory
{
    /** @param Closure(IsolationContext): void $validate */
    private function __construct(
        private Container $app,
        private ConnectionHygiene $hygiene,
        private Closure $validate,
        private string $frameKey,
    ) {}

    /** @param Closure(IsolationContext): void $validate */
    public static function declaration(
        string $id,
        Container $app,
        ConnectionHygiene $hygiene,
        Closure $validate,
        string $frameKey = ActiveScopeFrame::class,
    ): ParticipantDeclaration {
        return ParticipantDeclaration::product($id, new self($app, $hygiene, $validate, $frameKey));
    }

    public function create(): Facility
    {
        // Tenant requires a fresh facility identity for every entry, including nested frames.
        return clone $this;
    }

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        // Tenant compensates even a failed prepare. Snapshot the outer frame before host validation.
        $state->put('previous', $this->active());
        $candidate = $context->candidate();
        if ($candidate->kind !== ContextKind::Active) {
            return;
        }

        $isolation = $candidate->context ?? throw new ContextDenied;
        ($this->validate)($isolation);
        $resource = $context->require(new CapabilityId('tenant:database'));
        if (! $resource instanceof ResourceDescriptor) {
            throw new ContextDenied;
        }

        $generation = $resource->options['recovery_generation'] ?? null;
        $signed = $resource->options['signed_route'] ?? null;
        RecoveryGenerationFence::assertMatches($generation, is_array($signed) ? ($signed['recovery_generation'] ?? null) : null);

        /** @var string $generation */
        $state->put('current', new ActiveScopeFrame($isolation, $resource, $generation));
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $state->put('activated', true);
        $this->publish($state->get('current'));
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('activated') === true) {
            $this->publish($state->get('previous'));
        }
        $this->hygiene->assertIdle();
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        if ($this->active() !== $state->get('previous')) {
            throw new RuntimePoisoned;
        }
    }

    private function active(): ?ActiveScopeFrame
    {
        if (! $this->app->bound($this->frameKey)) {
            return null;
        }
        $frame = $this->app->make($this->frameKey);

        return $frame instanceof ActiveScopeFrame ? $frame : throw new ContextDenied;
    }

    private function publish(?ActiveScopeFrame $frame): void
    {
        if ($frame === null) {
            $this->app->forgetInstance($this->frameKey);
        } else {
            $this->app->instance($this->frameKey, $frame);
        }
    }
}
