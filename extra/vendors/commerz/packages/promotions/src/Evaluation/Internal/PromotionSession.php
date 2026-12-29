<?php

declare(strict_types=1);

namespace Commerz\Promotions\Evaluation\Internal;

use Commerz\Promotions\Campaigns\Data\CampaignBudget;
use Commerz\Promotions\Definitions\Data\PromotionVerdict;
use Commerz\Promotions\Rules\Enums\PromotionStage;
use Commerz\Quotes\Data\Rejection;
use Packman\Attributes\Internal;

/**
 * What the three promotion stages of one quote run share: the candidates loaded once, the rejections of presented
 * codes, the verdicts recorded so far (for explain), and the campaign spend and uses already taken by promotions
 * applied earlier in this quote. It holds no reference to the quote input, so the session map never keeps an input
 * alive.
 */
#[Internal]
final class PromotionSession
{
    /** @var list<PromotionVerdict> */
    private array $verdicts = [];

    /** @var array<string, array{minor: int, uses: int}> campaign id → discount minor and uses taken in this quote */
    private array $campaignTaken = [];

    /**
     * @param  array<string, list<CandidatePromotion>>  $candidates  by stage value, each in priority DESC, code ASC order
     * @param  list<Rejection>  $codeRejections
     */
    public function __construct(
        private readonly array $candidates,
        public readonly array $codeRejections,
    ) {}

    /** @return list<CandidatePromotion> the promotions of the stage that get a verdict, in the order they are tried */
    public function candidates(PromotionStage $stage): array
    {
        return array_values(array_filter(
            $this->candidates[$stage->value] ?? [],
            static fn (CandidatePromotion $candidate): bool => $candidate->isTried(),
        ));
    }

    /** @return list<CandidatePromotion> all tried candidates across stages, in stage order */
    public function allCandidates(): array
    {
        $all = [];

        foreach (PromotionStage::cases() as $stage) {
            foreach ($this->candidates($stage) as $candidate) {
                $all[] = $candidate;
            }
        }

        return $all;
    }

    public function record(PromotionVerdict $verdict): void
    {
        $this->verdicts[] = $verdict;
    }

    /** One applied promotion of this quote spent `$discountMinor` and took one campaign use. */
    public function takeCampaign(string $campaignId, int $discountMinor): void
    {
        $taken = $this->campaignTaken[$campaignId] ?? ['minor' => 0, 'uses' => 0];
        $this->campaignTaken[$campaignId] = [
            'minor' => $taken['minor'] + $discountMinor,
            'uses' => $taken['uses'] + 1,
        ];
    }

    /** The load-time snapshot with this quote's earlier takes already subtracted from what remains. */
    public function campaignBudgetFor(string $campaignId, CampaignBudget $snapshot): CampaignBudget
    {
        $taken = $this->campaignTaken[$campaignId] ?? null;

        if ($taken === null) {
            return $snapshot;
        }

        return new CampaignBudget(
            spendCapMinor: $snapshot->spendCapMinor,
            spentMinor: $snapshot->spentMinor + $taken['minor'],
            usageCap: $snapshot->usageCap,
            used: $snapshot->used + $taken['uses'],
            currency: $snapshot->currency,
        );
    }

    /** @return list<PromotionVerdict> */
    public function verdicts(): array
    {
        return $this->verdicts;
    }

    public function verdictFor(string $promotionId): ?PromotionVerdict
    {
        return array_find($this->verdicts, static fn (PromotionVerdict $verdict): bool => $verdict->promotion->value === $promotionId);
    }
}
