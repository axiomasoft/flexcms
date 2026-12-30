<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\StateMachine;

use InvalidArgumentException;

/**
 * Immutable declarative directed transition graph mapping source states to permitted target states.
 */
final readonly class TransitionGraph
{
    /** @var array<string, list<string>> */
    private array $transitions;

    /** @var list<string> */
    private array $states;

    /**
     * @param  array<array-key, mixed>  $transitions
     */
    public function __construct(array $transitions)
    {
        if ($transitions === []) {
            throw new InvalidArgumentException('TransitionGraph requires at least one source state.');
        }

        $normalized = [];
        $stateSet = [];

        foreach ($transitions as $from => $targets) {
            if (! is_string($from) || trim($from) === '') {
                throw new InvalidArgumentException('TransitionGraph source state must be a non-empty string.');
            }
            if (! is_array($targets) || ! array_is_list($targets)) {
                throw new InvalidArgumentException(sprintf('TransitionGraph targets for state "%s" must be a list.', $from));
            }

            $stateSet[$from] = true;
            $cleanTargets = [];
            foreach ($targets as $target) {
                if (! is_string($target) || trim($target) === '') {
                    throw new InvalidArgumentException(sprintf('TransitionGraph target under "%s" must be a non-empty string.', $from));
                }
                $stateSet[$target] = true;
                $cleanTargets[] = $target;
            }
            $normalized[$from] = array_values(array_unique($cleanTargets));
        }

        $this->transitions = $normalized;
        $this->states = array_keys($stateSet);
    }

    /**
     * @param  array<string, list<string>>  $transitions
     */
    public static function fromArray(array $transitions): self
    {
        return new self($transitions);
    }

    public function canTransition(string $from, string $to): bool
    {
        $targets = $this->transitions[$from] ?? null;
        if ($targets === null) {
            return false;
        }

        return in_array($to, $targets, true);
    }

    /**
     * @return list<string>
     */
    public function allowedTargets(string $from): array
    {
        return $this->transitions[$from] ?? [];
    }

    /**
     * @return list<string>
     */
    public function states(): array
    {
        return $this->states;
    }

    public function hasState(string $state): bool
    {
        return in_array($state, $this->states, true);
    }
}
