<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use CoreX\Access\Contracts\AccessChecker;
use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Extensions\Access;
use FlexCMS\Extensions\Catalog;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\RequestInstall;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Purchases
{
    public function index(): Response
    {
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser) {
            throw new Denied;
        }
        $checker = app(AccessChecker::class);
        $canInstall = $checker->allowed($user, SitesModule::NODE, 'install');
        $canDisable = $checker->allowed($user, SitesModule::NODE, 'extensions_disable');
        $subject = Access::check($site, $viewer, $canInstall ? 'install' : 'extensions_disable');
        $offers = [];
        foreach (Catalog::purchases($site)->get() as $purchase) {
            $packageId = $purchase->package_id;
            if (! is_string($packageId)) {
                continue;
            }
            $grant = Catalog::grant($site, $packageId)->first();
            $active = $grant !== null && ($grant->disabled_at ?? null) === null && ($grant->revoked_at ?? null) === null;
            $action = $active && $canDisable ? 'disable' : 'install';
            if ($action === 'install' && (! $canInstall || ($active && $grant->digest === $purchase->digest))) {
                continue;
            }
            $confirmation = [
                'action' => $action, 'identity' => $user->getAuthIdentifier(),
                'purchase' => $purchase->grant_id, 'package' => $packageId,
                'version' => $purchase->version, 'expected' => $grant->version ?? 0,
                'digest' => $action === 'disable' ? $grant->digest : $purchase->digest,
                'release' => app(InstallationMarkerReader::class)->activeRelease($site->installationId),
                'generation' => $action === 'disable' && app()->bound(PublicationHeadReader::class)
                    ? app(PublicationHeadReader::class)->currentGeneration($site)
                    : null,
                'operation' => (string) Str::uuid(),
            ];
            $offers[] = [$purchase, $action, Crypt::encryptString(json_encode($confirmation, JSON_THROW_ON_ERROR))];
        }
        $requests = DB::table('ext_requests')->where($site->key()->columns())->where('subject_id', $subject)
            ->latest('available_at')->limit(20)->get(['operation_key', 'stage', 'error_code']);

        return response()->view('extensions::purchases', ['site' => $site, 'offers' => $offers, 'requests' => $requests],
            200, ['Cache-Control' => 'private, no-store']);
    }

    public function submit(Request $request, string $action): Response
    {
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        Access::check($site, $viewer, $action === 'install' ? 'install' : 'extensions_disable');
        $token = $request->input('confirmation');
        if (array_diff(array_keys($request->all()), ['confirmation', '_token']) !== []
            || ! is_string($token) || strlen($token) > 4096) {
            throw new Denied('invalid', 422);
        }
        try {
            $input = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new Denied('invalid', 422);
        }
        if (! is_array($input)) {
            throw new Denied('invalid', 422);
        }
        if ($action === 'install') {
            app(RequestInstall::class)->handle($site, $viewer, $input);
        } else {
            app(DisablePackageAction::class)->handle($site, $viewer, $input);
        }

        return $this->index();
    }
}
