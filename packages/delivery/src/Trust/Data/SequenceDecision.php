<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class SequenceDecision
{
    public const string STATUS_NEW = 'new';

    public const string STATUS_EXACT_REPLAY = 'exact_replay';

    public const string STATUS_REGRESSION = 'sequence_regression';

    public const string STATUS_CONFLICT = 'sequence_conflict';

    public function __construct(
        public string $status,
        public SequenceFloor $nextFloor,
    ) {}

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_NEW || $this->status === self::STATUS_EXACT_REPLAY;
    }
}
