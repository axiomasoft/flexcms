<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Recovery\Data\OperatorApproval;
use FlexCMS\Delivery\Recovery\Data\OutcomeReport;
use FlexCMS\Delivery\Recovery\Data\RecoveryDecision;
use FlexCMS\Delivery\Recovery\Data\RecoveryReport;
use FlexCMS\Delivery\Recovery\Data\ReplayReport;
use FlexCMS\Delivery\Recovery\Data\RouteEvidence;

final readonly class RecoveryReadiness
{
    public const float MAX_RTO_SECONDS = 1800.0;

    /**
     * Separate operator gate for opening the isolated recovered instance.
     * Records `operatorWaitSeconds` separately from technical `rtoSeconds` (J8).
     * Any incomplete evidence or missing operator approval keeps `trafficAllowed = false`.
     */
    public function assess(RecoveryReport $report, OperatorApproval $approval): RecoveryDecision
    {
        $blocking = [];

        if (! $report->restored->valid) {
            $blocking[] = 'restored_set_invalid:'.$report->restored->reasonCode;
        }
        if (! $report->replay instanceof ReplayReport || ! $report->replay->complete) {
            $blocking[] = 'restrictions_incomplete:'.($report->replay->reasonCode ?? 'missing');
        }
        if (! $report->route instanceof RouteEvidence || $report->route->mode !== 'open') {
            $blocking[] = 'route_not_reopened';
        }
        if (! $report->outcomes instanceof OutcomeReport || ! $report->outcomes->reconciled) {
            $blocking[] = 'outcomes_unreconciled:'.($report->outcomes->reasonCode ?? 'missing');
        }
        if ($report->rtoSeconds > self::MAX_RTO_SECONDS) {
            $blocking[] = 'rto_exceeded';
        }
        if (! $approval->previousOwnerRetired) {
            $blocking[] = 'previous_owner_not_retired';
        }
        foreach ($approval->businessProbes as $probeName => $passed) {
            if ($passed !== true) {
                $blocking[] = 'business_probe_failed:'.$probeName;
            }
        }
        if (! $approval->approved || trim($approval->operatorId) === '') {
            $blocking[] = 'operator_approval_required';
        }

        $allowed = $blocking === [];

        return new RecoveryDecision(
            trafficAllowed: $allowed,
            decision: $allowed ? 'READY_TO_OPEN' : 'HOLD_RECOVERY_MODE',
            blockingReasons: $blocking,
            rtoSeconds: $report->rtoSeconds,
            operatorWaitSeconds: max(0.0, $approval->operatorWaitSeconds),
            rpoWalBytes: $report->rpoWalBytes,
            restoreEpoch: $report->route->restoreEpoch ?? ($report->reservation->restoreEpoch ?? ''),
            lastVerifiedRestrictionPosition: $report->replay->toPosition ?? $report->restored->restrictionPosition,
        );
    }
}
