<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Setup\Contracts\InstallationStore;
use Flex\Trust\TrustReceiptStore;
use Illuminate\Database\DatabaseManager;
use Psr\Clock\ClockInterface;

final readonly class InstallationMarker
{
    public function __construct(
        private InstallationStore $installations,
        private TrustReceiptStore $receipts,
        private DatabaseManager $database,
        private ClockInterface $clock,
    ) {}

    /** @return array<string, mixed> */
    private function marker(InstallPlan $plan): array
    {
        $binding = $plan->binding;
        $intent = $plan->intent;

        return [
            'installation_id' => $plan->installation,
            'edition' => $intent->receipt->profile,
            'activation_id' => Host::id('activation', $intent->state->activationId),
            'deployment_id' => $binding->deploymentId,
            'account_id' => $plan->account,
            'binding_id' => $binding->bindingId,
            'binding_generation' => $binding->bindingGeneration,
            'account_incarnation' => $binding->accountIncarnation,
            'restore_epoch' => $binding->restoreEpoch,
            'desired_release' => $intent->state->desiredRelease,
            'active_release' => null,
            'stage' => 'installing',
            'restriction_position' => 0,
            'restriction_digest' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function receipt(InstallPlan $plan): array
    {
        $receipt = $plan->intent->receipt;

        return [
            'installation_id' => $plan->installation,
            'issuer' => $receipt->issuer,
            'sequence' => $receipt->sequence,
            'receipt_id' => $receipt->receiptId,
            'stream' => 'entitlement',
            'envelope_digest' => $receipt->envelopeDigest,
            'payload_digest' => $receipt->envelopeDigest,
        ];
    }

    public function assertAbsent(): void
    {
        InstallFailure::check(! $this->installations->exists() && ! $this->receipts->exists(), 'foreign_marker');
    }

    public function create(InstallPlan $plan): void
    {
        $now = $this->clock->now();
        $this->installations->insert($this->marker($plan) + ['updated_at' => $now]);
        $this->receipts->insert($this->receipt($plan) + ['applied_at' => $now]);
    }

    public function activate(InstallPlan $plan): void
    {
        InstallFailure::check(
            $this->installations->activate($this->marker($plan), $this->active($plan)) === 1,
            'foreign_marker',
        );
    }

    /** @return array<string, string> */
    private function active(InstallPlan $plan): array
    {
        return ['stage' => 'ready', 'active_release' => $plan->intent->state->desiredRelease];
    }

    /** @return array<string, string|null> */
    public function readiness(InstallPlan $plan): array
    {
        $active = $this->active($plan);
        InstallFailure::check($this->installations->hasActive($plan->installation, $active), 'foreign_marker');

        return $active + ['plan' => $plan->intent->planHash, 'tree' => $plan->intent->state->verifiedTreeDigest];
    }

    /** @return array<string, mixed> */
    public function verify(InstallPlan $plan): array
    {
        $rows = $this->installations->readRows();
        $receipt = $this->receipt($plan);
        $expected = $this->marker($plan);
        if ($this->database->connection()->table('stp_steps')->where(Step::Ready->key($plan))->where('stage', 'done')->exists()) {
            $expected = array_replace($expected, $this->active($plan));
        }
        $first = $rows->first();
        $actual = is_object($first) ? (array) $first : [];
        unset($actual['updated_at']);
        InstallFailure::check(
            $rows->count() === 1
            && $actual === $expected
            && $this->receipts->count() === 1
            && $this->receipts->existsWhere($receipt),
            'foreign_marker',
        );

        return [
            'installation' => $plan->intent->state->installationId,
            'activation' => $plan->intent->state->activationId,
            'account' => $plan->account,
            'receipt' => $receipt,
            'plans' => array_column($plan->schemas, 'planDigest'),
        ];
    }
}
