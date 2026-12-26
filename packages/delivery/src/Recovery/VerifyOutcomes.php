<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Recovery\Data\OutcomeReport;
use FlexCMS\Delivery\Recovery\Data\RecoveryIntent;
use FlexCMS\Delivery\Recovery\Data\RouteEvidence;

final readonly class VerifyOutcomes
{
    /**
     * Verifies business outcomes on the isolated restored copy.
     * - In `cms` profile: does NOT require optional commerce classes or tables.
     * - In `store` profile: invokes the injected Storefront verifier (using `OutboxDispatcher::reconcile` GET-only
     *   against the independent ReceiptReceiver with automatic sending paused) and verifies exact order/effect parity:
     *   - zero duplicates in either set;
     *   - local order ID set === external receiver order ID set (`blocked_missing_order` if external receipt has no local order);
     *   - zero replayed POSTs;
     *   - every reconciliation confirmed `delivered`.
     *
     * @param  ?callable(RecoveryIntent, RouteEvidence): array{
     *     localOrderIds: list<string>,
     *     externalOrderIds: list<string>,
     *     externalEffects: int,
     *     replayedPosts: int,
     *     reconciliations: list<array<string, mixed>>
     * }  $storeVerifier
     */
    public function compare(
        RecoveryIntent $intent,
        RouteEvidence $route,
        ?callable $storeVerifier = null,
    ): OutcomeReport {
        if ($intent->profile !== 'store') {
            return new OutcomeReport(
                reconciled: true,
                reasonCode: 'cms_profile_no_store_outcomes',
                profile: $intent->profile,
                localOrderIds: [],
                externalOrderIds: [],
                externalEffects: 0,
                missingOrders: 0,
                replayedPosts: 0,
                reconciliations: [],
            );
        }

        if ($storeVerifier === null) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'store_verifier_missing',
                profile: $intent->profile,
                localOrderIds: [],
                externalOrderIds: [],
                externalEffects: 0,
                missingOrders: 0,
                replayedPosts: 0,
                reconciliations: [],
            );
        }

        $res = $storeVerifier($intent, $route);
        $localIds = $res['localOrderIds'];
        $externalIds = $res['externalOrderIds'];
        $externalEffects = (int) $res['externalEffects'];
        $replayedPosts = (int) $res['replayedPosts'];
        $reconciliations = $res['reconciliations'];

        // Check for duplicates BEFORE comparing sets (05-recovery.md §3).
        if (count($localIds) !== count(array_unique($localIds))
            || count($externalIds) !== count(array_unique($externalIds))) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'duplicate_order_ids',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        $missingLocally = array_values(array_diff($externalIds, $localIds));
        $missingExternally = array_values(array_diff($localIds, $externalIds));

        if ($missingLocally !== []) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'blocked_missing_order',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: count($missingLocally),
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        if ($missingExternally !== []) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'unconfirmed_external_outcome',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        if ($replayedPosts > 0) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'unexpected_replayed_post',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        if ($externalEffects !== count($localIds)) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'effect_count_mismatch',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        $confirmedByOrder = [];
        foreach ($reconciliations as $rec) {
            if (! is_array($rec)) {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: 'invalid_reconciliation_record',
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            if (($rec['status'] ?? null) !== 'delivered') {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: (string) ($rec['code'] ?? 'receipt_mismatch'),
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            $recOrderId = $rec['orderId'] ?? null;
            if (! is_string($recOrderId) || trim($recOrderId) === '') {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: 'invalid_reconciliation_record',
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            $recReceiptId = $rec['receiptId'] ?? null;
            if (! is_string($recReceiptId) || trim($recReceiptId) === '') {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: 'missing_receipt_id',
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            $recEpoch = $rec['epoch'] ?? null;
            if (! is_string($recEpoch) || ! hash_equals($route->restoreEpoch, $recEpoch)) {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: 'reconciliation_epoch_mismatch',
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            if (isset($confirmedByOrder[$recOrderId])) {
                return new OutcomeReport(
                    reconciled: false,
                    reasonCode: 'duplicate_reconciliation_order',
                    profile: $intent->profile,
                    localOrderIds: $localIds,
                    externalOrderIds: $externalIds,
                    externalEffects: $externalEffects,
                    missingOrders: 0,
                    replayedPosts: $replayedPosts,
                    reconciliations: $reconciliations,
                );
            }
            $confirmedByOrder[$recOrderId] = $rec;
        }

        if (array_diff($localIds, array_keys($confirmedByOrder)) !== []) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'unreconciled_orders',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        if (array_diff(array_keys($confirmedByOrder), $localIds) !== []) {
            return new OutcomeReport(
                reconciled: false,
                reasonCode: 'unexpected_reconciliation_order',
                profile: $intent->profile,
                localOrderIds: $localIds,
                externalOrderIds: $externalIds,
                externalEffects: $externalEffects,
                missingOrders: 0,
                replayedPosts: $replayedPosts,
                reconciliations: $reconciliations,
            );
        }

        return new OutcomeReport(
            reconciled: true,
            reasonCode: 'reconciled',
            profile: $intent->profile,
            localOrderIds: $localIds,
            externalOrderIds: $externalIds,
            externalEffects: $externalEffects,
            missingOrders: 0,
            replayedPosts: 0,
            reconciliations: $reconciliations,
        );
    }
}
