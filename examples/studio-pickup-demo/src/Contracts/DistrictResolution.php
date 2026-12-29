<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Contracts;

final readonly class DistrictResolution
{
    public const string STATUS_RESOLVED = 'resolved';

    public const string STATUS_AMBIGUOUS = 'ambiguous';

    public const string STATUS_UNRESOLVED = 'unresolved';

    /**
     * @param  list<string>  $candidates
     */
    private function __construct(
        public string $status,
        public ?string $district,
        public ?string $reason,
        public array $candidates = [],
    ) {}

    public static function resolved(string $district): self
    {
        return new self(self::STATUS_RESOLVED, $district, null);
    }

    /** @param list<string> $candidates */
    public static function ambiguous(string $reason, array $candidates = []): self
    {
        return new self(self::STATUS_AMBIGUOUS, null, $reason, $candidates);
    }

    public static function unresolved(string $reason): self
    {
        return new self(self::STATUS_UNRESOLVED, null, $reason);
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED && $this->district !== null && trim($this->district) !== '';
    }
}
