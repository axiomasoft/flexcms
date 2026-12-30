<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\StateMachine;

use DomainException;

/**
 * Thrown when a requested state transition is not permitted by the TransitionGraph.
 */
final class InvalidTransitionException extends DomainException
{
    /**
     * @param  list<string>  $allowedTargets
     */
    public function __construct(
        public readonly string $entityType,
        public readonly string $fromState,
        public readonly string $toState,
        public readonly array $allowedTargets = [],
    ) {
        parent::__construct(sprintf(
            'Transition %s -> %s is not allowed for %s (allowed: [%s]).',
            $this->fromState,
            $this->toState,
            $this->entityType,
            implode(', ', $this->allowedTargets),
        ));
    }
}
