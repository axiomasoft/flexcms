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
        $missingSlots = TemplateGuard::missingRequiredSlots($override->templateSource, $contract->requiredSlots);
        $baseAvailable = $contract->currentBaseHash !== null;
        $baseChanged = $baseAvailable && !hash_equals($override->baseHash, (string) $contract->currentBaseHash);
        $originMismatch = $contract->previousBaseHash !== null
            && !hash_equals($override->baseHash, $contract->previousBaseHash);

        $compatible = true;
        $requiresReview = false;
        $status = 'compatible';
        $reason = null;

        if ($override->viewContract !== $contract->version) {
            $compatible = false;
            $status = 'view_contract_mismatch';
            $reason = "view_contract_mismatch:expected={$contract->version},actual={$override->viewContract}";
        } elseif ($missingSlots !== []) {
            $compatible = false;
            $status = 'view_contract_mismatch';
            $reason = 'view_contract_mismatch:missing_required_slot:' . implode(',', $missingSlots);
        } elseif ($override->assets !== 'inherit' && $override->assetVersion !== $contract->assetVersion) {
            $compatible = false;
            $status = 'asset_version_mismatch';
            $reason = "asset_version_mismatch:expected={$contract->assetVersion},actual={$override->assetVersion}";
        } elseif ($originMismatch) {
            $compatible = false;
            $status = 'base_hash_mismatch';
            $reason = 'base_hash_mismatch';
        } elseif (!$baseAvailable) {
            $requiresReview = true;
            $status = 'incomplete_base';
            $reason = 'missing_base_snapshot';
        } elseif ($baseChanged) {
            $requiresReview = true;
            $status = 'review_required';
            $reason = 'base_source_changed';
        }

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
            sourceDiff: self::computeDiff(
                $contract->previousBaseSource ?? $contract->currentBaseSource,
                $baseChanged ? $contract->currentBaseSource : $override->templateSource,
                $baseChanged ? 'base_upgrade' : 'local_vs_base',
            ),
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
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function computeDiff(?string $from, ?string $to, string $kind): array
    {
        if ($from === null || $to === null) {
            return ['kind' => $kind, 'available' => false, 'removed' => [], 'added' => []];
        }

        $fromLines = explode("\n", rtrim($from, "\n"));
        $toLines = explode("\n", rtrim($to, "\n"));

        return [
            'kind' => $kind,
            'available' => true,
            'removed' => array_values(array_diff($fromLines, $toLines)),
            'added' => array_values(array_diff($toLines, $fromLines)),
        ];
    }
}
