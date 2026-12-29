<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Packman\Attributes\Internal;

/**
 * Builds one pipeline per operation from the core chain and the contributed stages. Pure (no container,
 * no config), deterministic (Kahn's algorithm, ties broken by stage id), and it reports every problem of
 * every definition in one InvalidPipelineException.
 */
#[Internal]
final class PipelineCompiler
{
    private const string OPERATION_ID = '/^[a-z][a-z0-9-]*(?:\.[a-z][a-z0-9-]*)+$/';

    private const string STAGE_ID = '/^[a-z][a-z0-9-]*(\.[a-z0-9][a-z0-9-]*)+$/';

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  list<OperationChain>  $operations
     * @param  list<StageDefinition>  $contributed
     * @param  list<string>  $capabilities  capability names a stage may require
     * @param  array<string, class-string<Stage>>  $unsafeReplacements  "operation:core.stage" => handler; tests only
     * @param  array<string, string>  $stageOwners  contributed stage id => plugin id (plugin operations only)
     */
    public function compile(array $operations, array $contributed, array $capabilities, array $unsafeReplacements = [], array $stageOwners = []): CompiledPipelines
    {
        $this->problems = [];
        $core = $this->coreChains($operations, $unsafeReplacements);
        $owners = [];

        foreach ($operations as $operation) {
            if ($operation->owner !== null) {
                $owners[$operation->id] = $operation->owner;
            }
        }
        $plugins = $this->validContributed($contributed, array_keys($core), $capabilities, $owners, $stageOwners);
        $pipelines = [];

        foreach ($operations as $operation) {
            if (! isset($core[$operation->id])) {
                continue;
            }

            $stages = [];

            foreach (Phase::ordered() as $phase) {
                $chain = array_values(array_filter($core[$operation->id], static fn (StageDefinition $s): bool => $s->phase === $phase));
                $added = array_values(array_filter(
                    $plugins,
                    static fn (StageDefinition $s): bool => $s->phase === $phase && in_array($operation->id, $s->operations, true),
                ));

                foreach ($this->order($operation->id, $phase, $chain, $added, $core[$operation->id], $plugins, $operation->terminal) as $definition) {
                    if ($definition->handler === null) {
                        // checkShape() recorded the problem; report the complete invalid graph below.
                        continue;
                    }
                    $stages[] = new CompiledStage(
                        id: $definition->id,
                        phase: $phase,
                        handler: $definition->handler,
                        effects: $definition->effects,
                        requires: $definition->requires,
                        channelTypes: $definition->channelTypes,
                        spaces: $definition->spaces,
                        core: str_starts_with($definition->id, 'core.'),
                        owner: $stageOwners[$definition->id] ?? null,
                    );
                }
            }

            if ($operation->owner !== null) {
                $this->checkPluginOperation($operation->id, $operation->owner, $stages, $stageOwners);
            }

            $pipelines[$operation->id] = new CompiledPipeline($operation->id, $stages, $operation->receipts, $operation->owner);
        }

        $this->throwProblems();

        ksort($pipelines);

        return new CompiledPipelines($pipelines);
    }

    private function throwProblems(): void
    {
        if ($this->problems !== []) {
            throw InvalidPipelineException::fromProblems($this->problems);
        }
    }

    /**
     * @param  list<OperationChain>  $operations
     * @param  array<string, class-string<Stage>>  $unsafeReplacements
     * @return array<string, list<StageDefinition>>
     */
    private function coreChains(array $operations, array $unsafeReplacements): array
    {
        $chains = [];

        foreach ($operations as $operation) {
            if (preg_match(self::OPERATION_ID, $operation->id) !== 1) {
                $this->problems[] = "{$operation->id}: operation id must be \"<area>.<verb>\" in lowercase kebab-case";

                continue;
            }

            if (isset($chains[$operation->id])) {
                $this->problems[] = "{$operation->id}: operation declared twice";

                continue;
            }

            $persist = 0;
            $seen = [];
            $chain = [];

            foreach ($operation->stages as $stage) {
                $key = "{$operation->id}:{$stage->id}";

                if (! str_starts_with($stage->id, 'core.') || isset($seen[$stage->id])) {
                    $this->problems[] = "{$operation->id}: core stage [{$stage->id}] must be unique and start with \"core.\"";

                    continue;
                }

                $seen[$stage->id] = true;
                $persist += $stage->phase === Phase::Persist ? 1 : 0;

                if (isset($unsafeReplacements[$key])) {
                    $stage = $stage->handledBy($unsafeReplacements[$key]);
                    unset($unsafeReplacements[$key]);
                }

                $this->checkShape($stage);
                $chain[] = $stage;
            }

            if ($operation->owner === null && $persist !== 1) {
                $this->problems[] = "{$operation->id}: needs exactly one core Persist stage, has {$persist}";
            }

            if ($operation->owner !== null && $persist !== 0) {
                $this->problems[] = "{$operation->id}: a plugin operation has no core Persist stage";
            }

            foreach ($operation->terminal as $terminal) {
                $phase = $this->phaseOf($chain, $terminal);
                $phaseChain = $phase instanceof Phase ? array_values(array_filter($chain, static fn (StageDefinition $s): bool => $s->phase === $phase)) : [];
                $closing = $this->closingRun($phaseChain, $operation->terminal);

                if (! in_array($terminal, array_map(static fn (StageDefinition $s): string => $s->id, $closing), true)) {
                    $this->problems[] = "{$operation->id}: terminal stage [{$terminal}] must be in the closing run of core stages of its phase";
                }
            }

            if (array_any($chain, static fn (StageDefinition $stage): bool => $stage->id === 'core.record-offline-push')) {
                $record = array_values(array_map(static fn (StageDefinition $s): string => $s->id, array_filter($chain, static fn (StageDefinition $s): bool => $s->phase === Phase::Record)));

                if ($operation->id !== 'message.send' || array_slice($record, -2) !== ['core.record-outbox', 'core.record-offline-push']
                    || ! in_array('core.record-outbox', $operation->terminal, true) || ! in_array('core.record-offline-push', $operation->terminal, true)) {
                    $this->problems[] = "{$operation->id}: Record must close with terminal pair [core.record-outbox, core.record-offline-push]";
                }
            }

            $chains[$operation->id] = $chain;
        }

        foreach (array_keys($unsafeReplacements) as $key) {
            $this->problems[] = "{$key}: unsafe replacement targets no core stage";
        }

        return $chains;
    }

    /**
     * @param  list<StageDefinition>  $contributed
     * @param  list<string>  $operations
     * @param  list<string>  $capabilities
     * @param  array<string, string>  $operationOwners  plugin operation id => plugin id
     * @param  array<string, string>  $stageOwners  stage id => plugin id
     * @return list<StageDefinition>
     */
    private function validContributed(array $contributed, array $operations, array $capabilities, array $operationOwners = [], array $stageOwners = []): array
    {
        $valid = [];
        $seen = [];

        foreach ($contributed as $stage) {
            $id = $stage->id;

            if (str_starts_with($id, 'core.')) {
                $this->problems[] = "{$id}: the \"core.\" prefix is reserved; core stages cannot be added, removed or replaced";

                continue;
            }

            if (preg_match(self::STAGE_ID, $id) !== 1) {
                $this->problems[] = "{$id}: stage id must be \"<owner>.<name>\" in lowercase kebab-case";

                continue;
            }

            if (isset($seen[$id])) {
                $this->problems[] = "{$id}: stage declared twice";

                continue;
            }

            $seen[$id] = true;
            $ok = $this->checkShape($stage);

            if ($stage->operations === []) {
                $this->problems[] = "{$id}: names no operation (for())";
                $ok = false;
            }

            foreach ($stage->operations as $operation) {
                if (! in_array($operation, $operations, true)) {
                    $this->problems[] = "{$id}: unknown operation [{$operation}]";
                    $ok = false;
                }
            }

            if ($stage->phase === Phase::Persist && ! $this->ownsPersist($stage, $operationOwners, $stageOwners)) {
                $this->problems[] = "{$id}: phase [persist] holds only the core write; write derived rows in [project]";
                $ok = false;
            }

            if ($stage->phase === Phase::Lock && $stage->effects === Effects::Db) {
                $this->problems[] = "{$id}: phase [lock] reserves database effects for core locks; write derived rows in [project] or [record]";
                $ok = false;
            }

            if ($stage->requires !== null && ! in_array($stage->requires, $capabilities, true)) {
                $this->problems[] = "{$id}: requires unknown capability [{$stage->requires}]";
                $ok = false;
            }

            if (in_array($id, $stage->after, true) || in_array($id, $stage->before, true)) {
                $this->problems[] = "{$id}: cannot be ordered relative to itself";
                $ok = false;
            }

            if ($ok) {
                $valid[] = $stage;
            }
        }

        usort($valid, static fn (StageDefinition $a, StageDefinition $b): int => strcmp($a->id, $b->id));

        return $valid;
    }

    /**
     * A Persist stage is the write of a plugin operation when every operation it names belongs to the stage's plugin.
     *
     * @param  array<string, string>  $operationOwners
     * @param  array<string, string>  $stageOwners
     */
    private function ownsPersist(StageDefinition $stage, array $operationOwners, array $stageOwners): bool
    {
        $owner = $stageOwners[$stage->id] ?? null;

        if ($owner === null || $stage->operations === []) {
            return false;
        }

        return array_all($stage->operations, fn (string $operation): bool => ! (($operationOwners[$operation] ?? null) !== $owner));
    }

    /**
     * A plugin operation authorizes with at least one unconditional Authorize stage of its own plugin (a stage of
     * another plugin, or one limited by capability, space or channel type, leaves runs unauthorized), confirms that
     * decision with an unconditional Reauthorize stage of its plugin (inside the space transaction, on the rows it
     * locks: membership, rank or archive may change between the two) and writes exactly once (one Persist stage).
     *
     * @param  list<CompiledStage>  $stages
     * @param  array<string, string>  $stageOwners
     */
    private function checkPluginOperation(string $operation, string $owner, array $stages, array $stageOwners): void
    {
        $owned = static fn (Phase $phase): array => array_filter($stages, static fn (CompiledStage $s): bool => $s->phase === $phase
            && ($stageOwners[$s->id] ?? null) === $owner
            && $s->requires === null && $s->spaces === [] && $s->channelTypes === []);
        $persist = count(array_filter($stages, static fn (CompiledStage $s): bool => $s->phase === Phase::Persist));

        if ($owned(Phase::Authorize) === []) {
            $this->problems[] = "{$operation}: PIPELINE_UNAUTHORIZED_OPERATION a plugin operation needs an unconditional [authorize] stage of its plugin";
        }

        if ($owned(Phase::Reauthorize) === []) {
            $this->problems[] = "{$operation}: PLUGIN_OPERATION_UNLOCKED a plugin operation needs an unconditional [reauthorize] stage of its plugin";
        }

        if ($persist !== 1) {
            $this->problems[] = "{$operation}: a plugin operation needs exactly one [persist] stage of its plugin, has {$persist}";
        }
    }

    /**
     * The terminal core stages that end a phase chain, in chain order.
     *
     * @param  list<StageDefinition>  $chain
     * @param  list<string>  $terminal
     * @return list<StageDefinition>
     */
    private function closingRun(array $chain, array $terminal): array
    {
        $closing = [];

        for ($i = count($chain) - 1; $i >= 0 && in_array($chain[$i]->id, $terminal, true); $i--) {
            array_unshift($closing, $chain[$i]);
        }

        return $closing;
    }

    /** @param  list<StageDefinition>  $chain */
    private function phaseOf(array $chain, string $id): ?Phase
    {
        foreach ($chain as $stage) {
            if ($stage->id === $id) {
                return $stage->phase;
            }
        }

        return null;
    }

    private function checkShape(StageDefinition $stage): bool
    {
        $ok = true;

        if (! $stage->phase instanceof Phase) {
            $this->problems[] = "{$stage->id}: has no phase (in())";

            return false;
        }

        if ($stage->handler === null) {
            $this->problems[] = "{$stage->id}: has no handler (handledBy())";
            $ok = false;
        } elseif (! is_subclass_of($stage->handler, Stage::class)) {
            $this->problems[] = "{$stage->id}: handler [{$stage->handler}] does not implement ".Stage::class;
            $ok = false;
        }

        if (! $stage->phase->allows($stage->effects)) {
            $this->problems[] = "{$stage->id}: effects [{$stage->effects->value}] are not allowed in phase [{$stage->phase->value}]";
            $ok = false;
        }

        if ($stage->phase === Phase::Persist && ($stage->requires !== null || $stage->spaces !== [] || $stage->channelTypes !== [])) {
            $this->problems[] = "{$stage->id}: phase [persist] must be unconditional; requires, spaces and channelTypes are forbidden";
            $ok = false;
        }

        return $ok;
    }

    /**
     * Kahn's algorithm over one phase of one operation. Edges: the fixed core chain, then every after/before
     * of the contributed stages; a contributed stage without anchors runs after the phase's last non-terminal
     * core stage, and every contributed stage runs before the closing run of terminal core stages.
     *
     * @param  list<StageDefinition>  $chain
     * @param  list<StageDefinition>  $added
     * @param  list<StageDefinition>  $allCore
     * @param  list<StageDefinition>  $allPlugins
     * @param  list<string>  $terminal
     * @return list<StageDefinition>
     */
    private function order(string $operation, Phase $phase, array $chain, array $added, array $allCore, array $allPlugins, array $terminal): array
    {
        /** @var array<string, StageDefinition> $nodes */
        $nodes = [];

        foreach ([...$chain, ...$added] as $stage) {
            $nodes[$stage->id] = $stage;
        }

        if ($nodes === []) {
            return [];
        }

        $phaseOf = [];

        foreach ([...$allCore, ...array_filter($allPlugins, static fn (StageDefinition $s): bool => in_array($operation, $s->operations, true))] as $stage) {
            $phaseOf[$stage->id] = $stage->phase;
        }

        /** @var array<string, array<string, true>> $edges */
        $edges = array_fill_keys(array_keys($nodes), []);
        $counter = count($chain);

        for ($i = 1; $i < $counter; $i++) {
            $edges[$chain[$i - 1]->id][$chain[$i]->id] = true;
        }

        $closing = array_map(static fn (StageDefinition $s): string => $s->id, $this->closingRun($chain, $terminal));
        $open = array_slice($chain, 0, count($chain) - count($closing));
        $lastCore = $open === [] ? null : $open[count($open) - 1]->id;

        foreach ($added as $stage) {
            $anchored = false;

            if ($closing !== []) {
                foreach (array_intersect($stage->after, $closing) as $closer) {
                    $this->problems[] = "{$stage->id}: cannot run after [{$closer}], which closes phase [{$phase->value}]";
                }

                $edges[$stage->id][$closing[0]] = true;
            }

            foreach (['after' => $stage->after, 'before' => $stage->before] as $direction => $anchors) {
                foreach ($anchors as $anchor) {
                    if (! isset($phaseOf[$anchor])) {
                        $this->problems[] = "{$stage->id}: anchor [{$anchor}] does not exist in operation [{$operation}]";

                        continue;
                    }

                    if ($phaseOf[$anchor] !== $phase) {
                        $this->problems[] = "{$stage->id}: anchor [{$anchor}] is in phase [{$phaseOf[$anchor]->value}], not [{$phase->value}] (operation [{$operation}])";

                        continue;
                    }

                    $anchored = true;

                    if ($direction === 'after') {
                        $edges[$anchor][$stage->id] = true;
                    } else {
                        $edges[$stage->id][$anchor] = true;
                    }
                }
            }

            if (! $anchored && $stage->after === [] && $stage->before === [] && $lastCore !== null) {
                $edges[$lastCore][$stage->id] = true;
            }
        }

        $incoming = array_fill_keys(array_keys($nodes), 0);

        foreach ($edges as $targets) {
            foreach (array_keys($targets) as $target) {
                $incoming[$target]++;
            }
        }

        $ready = array_keys(array_filter($incoming, static fn (int $n): bool => $n === 0));
        $ordered = [];

        while ($ready !== []) {
            sort($ready, SORT_STRING);
            $id = array_shift($ready);
            $ordered[] = $nodes[$id];

            foreach (array_keys($edges[$id]) as $target) {
                if (--$incoming[$target] === 0) {
                    $ready[] = $target;
                }
            }
        }

        if (count($ordered) !== count($nodes)) {
            $stuck = array_keys(array_filter($incoming, static fn (int $n): bool => $n > 0));
            sort($stuck, SORT_STRING);
            $this->problems[] = "{$operation}/{$phase->value}: ordering cycle between [".implode(', ', $stuck).']';
        }

        return $ordered;
    }
}
