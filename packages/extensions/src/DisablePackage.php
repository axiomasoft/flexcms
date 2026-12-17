<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use App\Publication\HideExtension;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\{Denied, SiteScope, Viewer};
use Illuminate\Support\Facades\DB;

final class DisablePackage
{
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        Access::write($site, $viewer, 'extensions_disable', function ($release) use ($site, $input) {
            $row = RequestInstall::intent($site, $input, 'disable', $release);
            $inserted = DB::table('ext_requests')->insertOrIgnore($row + [
                'stage' => 'disabled', 'history' => '["disabled"]',
                'result_refs' => json_encode(['version' => $input['expected'] + 1], JSON_THROW_ON_ERROR),
            ]);
            if (!$inserted) {
                RequestInstall::replay($row);
                return;
            }
            if (Catalog::grant($site, $input['package'])->where('digest', $input['digest'])
                ->where('version', $input['expected'])->whereNull('disabled_at')
                ->update(['disabled_at' => DB::raw('clock_timestamp()'), 'version' => $input['expected'] + 1]) !== 1) {
                throw new Denied('stale', 409);
            }
        });

        // The deny above survives an unavailable Publication service. A replay can finish the same bounded request.
        if ($input['generation'] !== null) {
            try {
                app(HideExtension::class)->handle($site, $viewer, new FallbackRequest(
                    ReadGrant::reference($input['package'], $input['digest'], $input['expected']),
                    $input['generation'], 'ext-'.$input['operation'],
                ));
            } catch (PublicationException $e) {
                if (!in_array($e->errorCode, ['unknown_extension_package', 'extension_not_used_in_publication'], true)) {
                    throw new Denied('fallback', 409);
                }
            }
        }
        return $input['operation'];
    }
}
