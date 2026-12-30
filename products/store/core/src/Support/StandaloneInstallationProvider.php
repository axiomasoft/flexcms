<?php

declare(strict_types=1);

namespace FlexStore\Core\Support;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use Illuminate\Database\ConnectionInterface;

/**
 * Standalone default StoreInstallationProvider (no FlexCMS\System dependency).
 * Reads installation identity and restore epoch from config('store.installation') or bound ExecutionContext.
 */
final class StandaloneInstallationProvider implements StoreInstallationProvider
{
    public function findInstallation(ConnectionInterface $db, ?string $installationId = null, bool $lock = false): ?object
    {
        $configured = config('store.installation');
        if (is_array($configured)
            && is_string($configured['installation_id'] ?? null)
            && is_string($configured['restore_epoch'] ?? null)) {
            if ($installationId !== null && $installationId !== $configured['installation_id']) {
                return null;
            }

            return (object) [
                'installation_id' => $configured['installation_id'],
                'restore_epoch' => $configured['restore_epoch'],
            ];
        }

        if (app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
            if ($installationId !== null && $installationId !== $ctx->installationId) {
                return null;
            }

            return (object) [
                'installation_id' => $ctx->installationId,
                'restore_epoch' => $ctx->restoreEpoch,
            ];
        }

        return null;
    }

    public function findCompletedStep(ExecutionContext $context, string $step): ?object
    {
        $refs = config('store.refs.'.$context->scope->scopeId);
        if (! is_array($refs)) {
            return null;
        }

        return (object) [
            'result_refs' => StrictJson::encodeCanonical($refs),
            'postcondition_digest' => StrictJson::digest($refs),
        ];
    }

    public function findCompletedStepsForSites(
        ConnectionInterface $db,
        string $installationId,
        array $siteIds,
        string $step,
        bool $sharedLock = false,
    ): array {
        $out = [];
        foreach ($siteIds as $siteId) {
            $refs = config('store.refs.'.$siteId);
            if (is_array($refs)) {
                $out[] = (object) [
                    'result_refs' => StrictJson::encodeCanonical($refs),
                    'postcondition_digest' => StrictJson::digest($refs),
                ];
            }
        }

        return $out;
    }
}
