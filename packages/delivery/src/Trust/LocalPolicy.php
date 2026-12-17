<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\PolicyDecision;
use FlexCMS\Delivery\Trust\Data\RequestedAction;
use FlexCMS\Delivery\Trust\Data\VerifiedReceipt;

final readonly class LocalPolicy
{
    public function decide(
        InstallationIdentity $identity,
        VerifiedReceipt $receipt,
        RequestedAction $action,
        DateTimeImmutable $now,
    ): PolicyDecision {
        if ($receipt->installationId !== $identity->installationId
            || $receipt->product !== $identity->product
            || $receipt->profile !== $identity->profile) {
            return new PolicyDecision(false, 'identity_mismatch', 'Receipt does not belong to this installation.');
        }

        return match ($action->action) {
            RequestedAction::ACTION_NEW_SALE => $this->decideNewSale($receipt),
            RequestedAction::ACTION_EXISTING_ORDER => new PolicyDecision(
                true,
                'read_after_authorization',
                'Existing accepted order remains readable/completable after subject authorization.',
            ),
            RequestedAction::ACTION_INSTALL_RELEASE => $this->decideRelease($receipt, $action, $now, false),
            RequestedAction::ACTION_OFFLINE_LOCAL_COPY => $this->decideRelease($receipt, $action, $now, true),
            default => new PolicyDecision(false, 'unknown_action', "Unknown policy action '{$action->action}'."),
        };
    }

    private function decideNewSale(VerifiedReceipt $receipt): PolicyDecision
    {
        if ($receipt->mode === 'sales_restricted' || $receipt->mode === 'read_only') {
            return new PolicyDecision(
                false,
                'store_restricted',
                "New sales are restricted by verified receipt mode '{$receipt->mode}'.",
            );
        }

        return new PolicyDecision(true, 'sale_allowed', 'New sale permitted under active entitlement.');
    }

    private function decideRelease(
        VerifiedReceipt $receipt,
        RequestedAction $action,
        DateTimeImmutable $now,
        bool $offline,
    ): PolicyDecision {
        $target = $action->baseReleaseId ?? $action->releaseId;
        if ($target === null || $target === '') {
            return new PolicyDecision(false, 'missing_release_id', 'Release identifier is required.');
        }

        $isGranted = in_array($target, $receipt->grantedReleases, true);
        if (! $isGranted) {
            return new PolicyDecision(
                false,
                'no_grant',
                "Release '{$target}' is not included in grantedReleases.",
            );
        }

        if ($offline) {
            if ($receipt->runGrant === 'perpetual' || $now < $receipt->updatesUntil) {
                return new PolicyDecision(
                    true,
                    'verify_local_copy',
                    'Already-granted release may be verified and restored offline.',
                );
            }

            return new PolicyDecision(false, 'run_grant_expired', 'Run grant expired.');
        }

        return new PolicyDecision(
            true,
            'verify_artifact',
            'Granted release is eligible for artifact verification.',
        );
    }
}
