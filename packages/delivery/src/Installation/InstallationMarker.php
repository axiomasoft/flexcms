<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use Illuminate\Support\Facades\DB;

final class InstallationMarker
{
    private function marker(InstallPlan $plan): array
    {
        $binding = $plan->binding;
        $intent = $plan->intent;
        return ['installation_id'=>$plan->installation, 'profile'=>$intent->receipt->profile,
            'activation_id'=>Host::id('activation', $intent->state->activationId), 'deployment_id'=>$binding->deploymentId,
            'account_id'=>$plan->account, 'binding_id'=>$binding->bindingId, 'binding_generation'=>$binding->bindingGeneration,
            'account_incarnation'=>$binding->accountIncarnation, 'restore_epoch'=>$binding->restoreEpoch,
            'desired_release'=>$intent->state->desiredRelease, 'active_release'=>null, 'stage'=>'installing',
            'restriction_position'=>0, 'restriction_digest'=>null];
    }

    private function receipt(InstallPlan $plan): array
    {
        $receipt = $plan->intent->receipt;
        return ['installation_id'=>$plan->installation, 'issuer'=>$receipt->issuer, 'sequence'=>$receipt->sequence,
            'receipt_id'=>$receipt->receiptId, 'receipt_digest'=>$receipt->envelopeDigest];
    }

    public function create(InstallPlan $plan): void
    {
        DB::table('dlv_installations')->insert($this->marker($plan));
        DB::table('dlv_receipts')->insert($this->receipt($plan) + ['verified_at'=>now()]);
    }

    public function verify(InstallPlan $plan): array
    {
        $rows = DB::table('dlv_installations')->useWritePdo()->limit(2)->get();
        $receipt = $this->receipt($plan);
        InstallFailure::check($rows->count() === 1 && (array)$rows->first() === $this->marker($plan)
            && DB::table('dlv_receipts')->count() === 1 && DB::table('dlv_receipts')->where($receipt)->exists(), 'foreign_marker');
        return ['installation'=>$plan->intent->state->installationId, 'activation'=>$plan->intent->state->activationId,
            'account'=>$plan->account, 'receipt'=>$receipt, 'plans'=>array_column($plan->schemas, 'planDigest')];
    }
}
