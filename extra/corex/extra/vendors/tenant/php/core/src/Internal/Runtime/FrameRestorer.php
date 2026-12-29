<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use Packman\Attributes\Internal;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Verification\BindingMismatch;
use Throwable;

/**
 * @internal Undoes one frame without publishing anything: re-resolves the previous frame's selection
 * pinned to its binding, restores and verifies every started participant in reverse order, then
 * re-verifies the previous binding and extensions. Every failure is collected, none stops the walk;
 * the runtime decides whether to publish or poison.
 */
#[Internal]
final readonly class FrameRestorer
{
    public function __construct(private SelectionResolver $selections) {}

    public function restore(Frame $frame, ?Frame $previous): RestoreOutcome
    {
        $failures = [];
        $resolved = null;
        try {
            if ($previous !== null) {
                $s = $previous->selection;
                $binding = $previous->resolved->context->context?->binding;
                $pinned = match ($s->mode) {
                    IsolationMode::Central => Selection::central($s->expectedProfile),
                    IsolationMode::Single => Selection::single($s->identity ?? throw new BindingMismatch, $s->extensions, $binding),
                    IsolationMode::Tenant => Selection::tenant($s->identity ?? throw new BindingMismatch, $s->expectedProfile, $s->extensions, $binding),
                };
                $resolved = $this->selections->resolve($pinned, $previous->purpose);
            }
        } catch (Throwable $failure) {
            $failures[] = $failure;
        }
        $restore = new RestorePhaseContext($resolved->context ?? $frame->previous, $resolved->facets ?? self::emptyFacets(), $failures === []);
        try {
            foreach (array_reverse($frame->started) as [$facility, $state]) {
                try {
                    $facility->restore($restore, $state);
                } catch (Throwable $failure) {
                    $failures[] = $failure;
                }
                try {
                    $facility->verify($restore, $state);
                } catch (Throwable $failure) {
                    $failures[] = $failure;
                }
            }
        } finally {
            $restore->close();
        }
        if ($previous !== null && $resolved !== null) {
            try {
                $this->selections->verifyBinding($previous->selection, $resolved);
                if ($previous->selection->extensions !== []) {
                    $phase = new ActivationPhaseContext($resolved->context, $resolved->facets);
                    try {
                        $this->selections->validateExtensions($previous->selection, $phase, $previous->purpose);
                    } finally {
                        $phase->close();
                    }
                }
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }

        return new RestoreOutcome($resolved, $failures);
    }

    private static function emptyFacets(): FacetBindings
    {
        /** @var ?FacetBindings $empty */
        static $empty = null;

        return $empty ??= new FacetBindings([]);
    }
}
