<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

use InvalidArgumentException;
use stdClass;

final readonly class WireResult
{
    public function __construct(
        public int $status,
        public WireOutcome $outcome,
        public bool $replayed = false,
        public ?stdClass $data = null,
        public ?stdClass $problem = null,
        public ?int $revision = null,
    ) {
        if (($outcome === WireOutcome::Applied && (! in_array($status, [200, 202], true) || $problem !== null))
            || ($outcome !== WireOutcome::Applied && ($status < 400 || $status > 599 || $problem === null || $data !== null || $replayed))
            || ($revision !== null && ($revision < 0 || $revision > 9_007_199_254_740_991))
            || ($problem !== null && ($problem->status ?? null) !== $status)
        ) {
            throw new InvalidArgumentException('Invalid Wire result.');
        }
    }

    public static function applied(?stdClass $data = null, int $status = 200, ?int $revision = null): self
    {
        return new self($status, WireOutcome::Applied, data: $data, revision: $revision);
    }

    public function asReplay(): self
    {
        return new self($this->status, $this->outcome, true, $this->data, revision: $this->revision);
    }
}
