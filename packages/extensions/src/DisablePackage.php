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
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        Access::write($site, $viewer, 'extensions_disable', function ($release) use ($site, $input) {
            $row = RequestInstall::intent($site, $input, 'disable', $release);
            $inserted = DB::table('ext_requests')->insertOrIgnore($row + [
                'stage' => 'disabled', 'history' => '["disabled"]',
                'result_refs' => json_encode(['version' => $input['expected'] + 1], JSON_THROW_ON_ERROR),
            ]);
            if (! $inserted) {
                RequestInstall::replay($row);

                return;
            }
            if (Catalog::grant($site, $input['package'])->where('digest', $input['digest'])
                ->where('version', $input['expected'])->whereNull('disabled_at')
                ->update(['disabled_at' => DB::raw('clock_timestamp()'), 'version' => $input['expected'] + 1]) !== 1) {
                throw new Denied('stale', 409);
            }
        });

        return $input['operation'];
    }
}
