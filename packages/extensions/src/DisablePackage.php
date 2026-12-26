<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Persists the extension disable decision inside Extensions' own transaction.
 * Publication fallback coordination lives in host `App\Publication\DisableExtensionCoordinator`.
 */
final class DisablePackage implements DisablePackageAction
{
    /** @param array<string, mixed> $input */
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        $expected = $input['expected'] ?? null;
        $package = $input['package'] ?? null;
        $digest = $input['digest'] ?? null;
        $operation = $input['operation'] ?? null;
        if (! is_int($expected) || ! is_string($package) || ! is_string($digest) || ! is_string($operation)) {
            throw new Denied('invalid', 422);
        }
        Access::write($site, $viewer, 'extensions_disable', function (string $release) use ($site, $input, $expected, $package, $digest): void {
            $row = RequestInstall::intent($site, $input, 'disable', $release);
            $inserted = DB::table('ext_requests')->insertOrIgnore($row + [
                'stage' => 'disabled', 'history' => '["disabled"]',
                'result_refs' => json_encode(['version' => $expected + 1], JSON_THROW_ON_ERROR),
            ]);
            if ($inserted === 0) {
                RequestInstall::replay($row);

                return;
            }
            if (Catalog::grant($site, $package)->where('digest', $digest)
                ->where('version', $expected)->whereNull('disabled_at')
                ->update(['disabled_at' => DB::raw('clock_timestamp()'), 'version' => $expected + 1]) !== 1) {
                throw new Denied('stale', 409);
            }
        });

        return $operation;
    }
}
