<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Pipeline;

use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\Authorization\Internal\Pipeline\Stages\AfterStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\AuthorityStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\BeforeStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\BoundaryStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\RestrictionStage;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\StateToken;
use Closure;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class AccessPipeline
{
    public function __construct(private BoundaryStage $boundary, private BeforeStage $before, private AuthorityStage $authority, private RestrictionStage $restrictions, private AfterStage $after) {}

    /** @param array{?Decision, list<Restriction>, ?Decision}|null $started
     * @param  Closure(EvaluationFrame): void|null  $capture
     */
    public function evaluate(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, PermissionDefinition $definition, Trace $trace, ?Decision $denial = null, bool $deferred = false, ?Closure $capture = null, ?array $started = null): Decision
    {
        [$decision, $restrictions, $restrictionDenial] = $started ?? $this->start($request, $frame, $trace, $denial);

        if ($decision === null) {
            [$frame,$decision] = $this->authority->decide($request, $frame, $catalog, $definition, $trace);

            if ($trace->enabled) {
                $trace->record('authority', $decision->reason->value, null, null, [], $decision->allowed() ? 'pass' : 'deny');
            }
        } elseif ($trace->enabled) {
            foreach (['sources', 'superadmin', 'policy', 'authority'] as $stage) {
                $trace->record($stage, 'skipped');
            }
        }

        if ($decision->allowed()) {
            $decision = $restrictionDenial ?? $this->restrictions->decide($request, $frame, $restrictions, $trace) ?? $decision;
        } elseif ($trace->enabled) {
            $trace->record('restriction', 'skipped');
        }

        if ($deferred) {
            $capture?->__invoke($frame);

            return $decision;
        }

        return $this->complete($request, $frame, $decision, $trace);
    }

    /** @return array{?Decision, list<Restriction>, ?Decision} */
    public function start(AccessRequest $request, EvaluationFrame $frame, Trace $trace, ?Decision $denial): array
    {
        if ($trace->enabled) {
            $trace->inputs($frame);
            $trace->record('prepare', 'prepared');
        }
        $restrictions = [];
        $restrictionDenial = null;

        if ($frame->panel()->restrictions() !== []) {
            try {
                $restrictions = $this->restrictions->resolve($frame);
            } catch (Throwable $error) {
                $trace->error('restriction', 'restriction_error', 'restrictions', $error);
                $restrictionDenial = Decision::deny(DecisionReason::RestrictionError, $frame->state(), $frame->scope(), 'restrictions');
            }
            $restrictionDenial ??= $this->restrictions->validateKeys($frame, $restrictions, $trace);
        }

        $decision = $denial ?? $this->boundary->decide($frame);

        if ($trace->enabled) {
            $trace->record('boundary', $decision?->reason->value ?? 'pass', null, null, [], $decision === null ? 'pass' : 'deny');
        }

        if ($decision === null) {
            $decision = $this->before->decide($request, $frame, $trace);
        } elseif ($trace->enabled) {
            $trace->record('before', 'skipped');
        }

        return [$decision, $restrictions, $restrictionDenial];
    }

    public function complete(AccessRequest $request, EvaluationFrame $frame, Decision $decision, Trace $trace, bool $confirm = true): Decision
    {
        $confirmed = true;

        if ($confirm && $frame->readAttempt !== null) {
            try {
                $frame = $frame->readAttempt->confirm($frame);
                // A read that stayed inconsistent consumed no state.
                $frame = $decision->reason === DecisionReason::ConsistencyError ? $frame->readAttempt?->discardedFrame($frame) ?? $frame : $frame;
            } catch (Throwable $error) {
                $confirmed = false;
                $trace->error('state', 'source_error', 'dynamic_sources', $error);
                $decision = Decision::failed(DecisionReason::SourceError, $frame->state(), $frame->scope(), 'dynamic_sources');
            }
        }

        if ($decision->state !== $frame->state()) {
            $decision = $decision->allowed()
                ? Decision::allow($decision->reason, $frame->state(), $decision->scope, $decision->component, $decision->grants, $decision->message, $decision->status, $decision->code)
                : Decision::deny($decision->reason, $frame->state(), $decision->scope, $decision->component, $decision->message, $decision->status, $decision->code);
        }

        if ($trace->enabled) {
            $trace->record('state', $confirmed ? 'confirmed' : 'source_error', null, null, ['sources' => array_map(static fn (StateToken $state): array => $state->fields(), $frame->sourceStates)], $confirmed ? 'pass' : 'error');
        }
        $this->after->observe($request, $frame, $decision, $trace);

        return $decision;
    }
}
