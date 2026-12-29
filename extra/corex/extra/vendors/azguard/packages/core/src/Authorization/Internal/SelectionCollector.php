<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use Packman\Attributes\Internal;

/**
 * @internal Collects and validates visibility assignment-scope witnesses across sources under the 1,000-ref
 * and 1,000-witness materialization budgets.
 */
#[Internal]
final class SelectionCollector
{
    private const int BUDGET = 1000;

    /** @var list<array{Source, Grant|RoleContribution, bool}> */
    private array $result = [];

    /** @var array<string, true> */
    private array $allRefs = [];

    /**
     * Validates and appends every selection returned by a source for the visibility query.
     *
     * @param  list<AssignmentScopeSelection|null>|null  $selections
     */
    public function add(Source $source, ?array $selections, EvaluationFrame $frame, ?string $type): void
    {
        if ($selections === null || in_array(null, $selections, true)) {
            throw new VisibilityNotSupportedException('unsupported_selection', $source::class);
        }

        foreach ($selections as $selection) {
            $refs = $this->collectRefs($source, $selection, $type);
            $this->collectWitnesses($source, $selection, $frame, $type, $refs);
        }
    }

    /** @return list<array{Source, Grant|RoleContribution, bool}> */
    public function witnesses(): array
    {
        return $this->result;
    }

    /** @return array<string, true> */
    private function collectRefs(Source $source, AssignmentScopeSelection $selection, ?string $type): array
    {
        $refs = [];
        foreach ($selection->refs() as $ref) {
            // Without a resource mapping, concrete assignments cannot apply (including alias "global").
            if ($type === null) {
                continue;
            }

            if ($ref->type() !== $type) {
                throw new InvalidSourceContributionException('Selection reference has a different scope type.');
            }
            $refs[$ref->key()] = true;
            $this->allRefs[$ref->key()] = true;

            if (count($this->allRefs) > self::BUDGET) {
                throw new VisibilityNotSupportedException('selection_budget', $source::class);
            }
        }

        return $refs;
    }

    /** @param array<string, true> $refs */
    private function collectWitnesses(Source $source, AssignmentScopeSelection $selection, EvaluationFrame $frame, ?string $type, array $refs): void
    {
        foreach ($selection->contributions() as $item) {
            if (count($this->result) >= self::BUDGET) {
                throw new VisibilityNotSupportedException('selection_budget', $source::class);
            }

            $ref = $item->scope->context;

            if ($type === null && ! $ref->isGlobal()) {
                continue;
            }

            if (! $ref->isGlobal()) {
                $this->allRefs[$ref->key()] = true;

                if (count($this->allRefs) > self::BUDGET) {
                    throw new VisibilityNotSupportedException('selection_budget', $source::class);
                }
            }

            if ($item->source !== $source->id()
                || ($item instanceof Grant && $item->pattern->panel() !== $frame->panel()->id())
                || ($item->role !== null && $item->role->panel() !== $frame->panel()->id())
                || (! $ref->isGlobal() && $ref->type() !== $type)
                || (! $ref->isGlobal() && ! $selection->isEverywhere() && ! isset($refs[$ref->key()]))
                || ($ref->isGlobal() && ! $selection->isEverywhere())
                || (! $item->scope->tenant->equals($frame->scope()->tenant) && ! $item->scope->tenant->isGlobal())) {
                throw new InvalidSourceContributionException('Selection witness differs from its source, panel or scope.');
            }

            $this->result[] = [$source, $item, $selection->appliesInEveryContext()];
        }
    }
}
