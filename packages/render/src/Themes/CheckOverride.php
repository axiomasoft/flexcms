<?php

declare(strict_types=1);

namespace FlexCMS\Render\Themes;

use FlexCMS\Render\Data\CompatibilityEntry;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Internal\TemplateGuard;

/**
 * Compares a theme/project override against its base release snapshot and target ViewContract.
 */
final class CheckOverride
{
    public function handle(OverrideDescriptor $override, ViewContract $contract): CompatibilityEntry
    {
        $missingSlots = TemplateGuard::missingRequiredSlots(
            $override->templateSource,
            $contract->requiredSlots,
            $contract->contractVariables,
        );
        $declaredMissing = $override->declaredSlots !== []
            ? array_values(array_diff($contract->requiredSlots, $override->declaredSlots))
            : [];

        $originHashAvailable = $contract->previousBaseHash !== null;
        $originSourceMatchesDigest = $originHashAvailable
            && $contract->previousBaseSource !== null
            && hash_equals($contract->previousBaseHash, hash('sha256', $contract->previousBaseSource));
        $originSnapshotDigestMismatch = $originHashAvailable
            && $contract->previousBaseSource !== null
            && ! $originSourceMatchesDigest;
        $currentBaseAvailable = $contract->currentBaseHash !== null;
        $baseAvailable = $originSourceMatchesDigest && $currentBaseAvailable;
        $baseChanged = $baseAvailable && ! hash_equals($override->baseHash, $contract->currentBaseHash);
        $originMismatch = $originHashAvailable
            && ! hash_equals($override->baseHash, $contract->previousBaseHash);
        $basePathMismatch = $contract->expectedBasePath !== null
            && $override->basePath !== $contract->expectedBasePath;

        $compatible = true;
        $requiresReview = false;
        $status = 'compatible';
        $reason = null;

        if ($override->viewContract !== $contract->version) {
            $compatible = false;
            $status = 'view_contract_mismatch';
            $reason = "view_contract_mismatch:expected={$contract->version},actual={$override->viewContract}:{$override->overridePath}";
        } elseif ($missingSlots !== []) {
            $compatible = false;
            $status = 'view_contract_mismatch';
            $reason = 'view_contract_mismatch:missing_required_slot:'.implode(',', $missingSlots).':'.$override->overridePath;
        } elseif ($declaredMissing !== []) {
            $compatible = false;
            $status = 'view_contract_mismatch';
            $reason = 'view_contract_mismatch:declared_slots_missing:'.implode(',', $declaredMissing).':'.$override->overridePath;
        } elseif ($override->assets !== 'inherit' && $override->assetVersion !== $contract->assetVersion) {
            $compatible = false;
            $status = 'asset_version_mismatch';
            $reason = "asset_version_mismatch:expected={$contract->assetVersion},actual={$override->assetVersion}";
        } elseif ($basePathMismatch) {
            $compatible = false;
            $status = 'base_path_mismatch';
            $reason = "base_path_mismatch:expected={$contract->expectedBasePath},actual={$override->basePath}";
        } elseif ($originSnapshotDigestMismatch) {
            $compatible = false;
            $status = 'base_hash_mismatch';
            $reason = 'base_snapshot_digest_mismatch';
        } elseif ($originMismatch) {
            $compatible = false;
            $status = 'base_hash_mismatch';
            $reason = 'base_hash_mismatch';
        } elseif (! $originHashAvailable && $currentBaseAvailable && ! hash_equals($override->baseHash, $contract->currentBaseHash)) {
            $compatible = false;
            $status = 'stale_base_digest';
            $reason = 'stale_base_digest';
        } elseif (! $originHashAvailable && $currentBaseAvailable && hash_equals($override->baseHash, $contract->currentBaseHash)) {
            $compatible = true;
            $requiresReview = false;
            $status = 'compatible';
            $reason = null;
        } elseif (! $baseAvailable) {
            $requiresReview = true;
            $status = 'incomplete_base';
            $reason = 'missing_base_snapshot';
        } elseif ($baseChanged) {
            $requiresReview = true;
            $status = 'review_required';
            $reason = 'base_source_changed';
        }

        $originSource = $originSourceMatchesDigest ? $contract->previousBaseSource : null;
        $baseToNew = self::computeDiff(
            $originSource,
            $contract->currentBaseSource,
            'base_upgrade',
        );
        $baseToLocal = self::computeDiff(
            $originSource,
            $override->templateSource,
            'local_vs_base',
        );
        $sourceDiff = $baseChanged ? $baseToNew : $baseToLocal;

        return new CompatibilityEntry(
            block: $override->block,
            variant: $override->variant,
            owner: $override->owner,
            overridePath: $override->overridePath,
            baseRelease: $override->baseRelease,
            basePath: $override->basePath,
            baseHash: $override->baseHash,
            currentBaseHash: $contract->currentBaseHash,
            viewContract: $override->viewContract,
            compatible: $compatible,
            baseAvailable: $baseAvailable,
            baseChanged: $baseChanged,
            requiresReview: $requiresReview,
            status: $status,
            reason: $reason,
            sourceDiff: $sourceDiff,
            expectedInputs: [
                'viewContract' => $contract->version,
                'requiredSlots' => $contract->requiredSlots,
                'requiredInputs' => $contract->requiredInputs,
                'missingSlots' => $missingSlots,
            ],
            assets: [
                'policy' => is_string($override->assets) ? $override->assets : 'replace',
                'assetVersion' => $override->assetVersion,
                'expected' => $contract->expectedAssets,
                'replaced' => $override->replacedAssets,
            ],
            comparisons: [
                'baseToNew' => $baseToNew,
                'baseToLocal' => $baseToLocal,
            ],
        );
    }

    /**
     * Computes an ordered line-by-line LCS diff so line reorderings are never hidden.
     *
     * @return array<string, mixed>
     */
    private static function computeDiff(?string $from, ?string $to, string $kind): array
    {
        if ($from === null || $to === null) {
            return [
                'kind' => $kind,
                'available' => false,
                'removed' => [],
                'added' => [],
                'operations' => [],
            ];
        }

        $normFrom = str_replace(["\r\n", "\r"], "\n", $from);
        $normTo = str_replace(["\r\n", "\r"], "\n", $to);
        $fromLines = explode("\n", rtrim($normFrom, "\n"));
        $toLines = explode("\n", rtrim($normTo, "\n"));

        $n = count($fromLines);
        $m = count($toLines);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                if ($fromLines[$i] === $toLines[$j]) {
                    $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
                } else {
                    $dp[$i][$j] = max($dp[$i + 1][$j], $dp[$i][$j + 1]);
                }
            }
        }

        $removed = [];
        $added = [];
        $operations = [];
        $i = 0;
        $j = 0;

        while ($i < $n && $j < $m) {
            if ($fromLines[$i] === $toLines[$j]) {
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $removed[] = $fromLines[$i];
                $operations[] = ['op' => 'remove', 'line' => $i + 1, 'text' => $fromLines[$i]];
                $i++;
            } else {
                $added[] = $toLines[$j];
                $operations[] = ['op' => 'add', 'line' => $j + 1, 'text' => $toLines[$j]];
                $j++;
            }
        }

        while ($i < $n) {
            $removed[] = $fromLines[$i];
            $operations[] = ['op' => 'remove', 'line' => $i + 1, 'text' => $fromLines[$i]];
            $i++;
        }

        while ($j < $m) {
            $added[] = $toLines[$j];
            $operations[] = ['op' => 'add', 'line' => $j + 1, 'text' => $toLines[$j]];
            $j++;
        }

        return [
            'kind' => $kind,
            'available' => true,
            'removed' => $removed,
            'added' => $added,
            'operations' => $operations,
        ];
    }
}
