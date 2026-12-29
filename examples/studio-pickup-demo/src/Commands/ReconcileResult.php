<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

final readonly class ReconcileResult
{
    /**
     * @param  list<array{id: string, locale: string, version: int, oldDistrict: string, expectedDistrict: ?string, oldSourceDigest: string, newSourceDigest: string, reason: string}>  $staleDetected
     * @param  list<array{id: string, locale: string, version: int, manualDistrict: string, oldSourceDigest: string, newSourceDigest: string}>  $manualReviewRequired
     * @param  list<array{id: string, locale: string, version: int, reason: string}>  $disputed
     */
    public function __construct(
        public int $totalScanned,
        public int $unchangedVerified,
        public int $preservedManual,
        public int $remediated,
        public int $remediatedToNull,
        public int $nullRemaining,
        public array $staleDetected,
        public array $manualReviewRequired,
        public array $disputed,
    ) {}

    public function isClean(): bool
    {
        return $this->nullRemaining === 0
            && $this->staleDetected === []
            && $this->manualReviewRequired === []
            && $this->disputed === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'totalScanned' => $this->totalScanned,
            'unchangedVerified' => $this->unchangedVerified,
            'preservedManual' => $this->preservedManual,
            'remediated' => $this->remediated,
            'remediatedToNull' => $this->remediatedToNull,
            'nullRemaining' => $this->nullRemaining,
            'staleDetected' => $this->staleDetected,
            'manualReviewRequired' => $this->manualReviewRequired,
            'disputed' => $this->disputed,
        ];
    }
}
