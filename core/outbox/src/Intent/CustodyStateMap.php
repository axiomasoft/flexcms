<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use InvalidArgumentException;

/**
 * Product-neutral custody effect lifecycle state map (S17-6).
 *
 * Host applications may supply custom lifecycle status vocabularies while chassis defaults
 * remain strictly neutral (`pending`, `submitting`, `uncertain`, `completed`, `failed`).
 */
final readonly class CustodyStateMap
{
    private const string STATUS_PATTERN = '/\A[a-z][a-z0-9_]{1,62}\z/';

    /** @var non-empty-list<string> */
    public array $allowedStatuses;

    /** @var non-empty-list<string> */
    public array $terminalSuccessStatuses;

    /**
     * @param  list<string>  $extraAllowedStatuses
     * @param  non-empty-list<string>  $terminalSuccessStatuses
     */
    public function __construct(
        public string $initialStatus = 'pending',
        public string $inProgressStatus = 'submitting',
        public string $uncertainStatus = 'uncertain',
        public string $successStatus = 'completed',
        public string $failureStatus = 'failed',
        public array $extraAllowedStatuses = [],
        array $terminalSuccessStatuses = ['completed'],
    ) {
        /** @phpstan-ignore identical.alwaysFalse */
        if ($terminalSuccessStatuses === []) {
            throw new InvalidArgumentException('CustodyStateMap::$terminalSuccessStatuses must be a non-empty list.');
        }

        $uniqueTerminal = array_values(array_unique($terminalSuccessStatuses));
        $all = array_values(array_unique([
            $this->initialStatus,
            $this->inProgressStatus,
            $this->uncertainStatus,
            $this->successStatus,
            $this->failureStatus,
            ...$this->extraAllowedStatuses,
            ...$uniqueTerminal,
        ]));

        foreach ($all as $status) {
            if (preg_match(self::STATUS_PATTERN, $status) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid custody effect status "%s".', $status));
            }
        }

        $this->terminalSuccessStatuses = $uniqueTerminal;
        $this->allowedStatuses = $all;
    }

    public function isTerminalSuccess(string $status): bool
    {
        return in_array($status, $this->terminalSuccessStatuses, true);
    }

    public function isAllowed(string $status): bool
    {
        return in_array($status, $this->allowedStatuses, true);
    }
}
