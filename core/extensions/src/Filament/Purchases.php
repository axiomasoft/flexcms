<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament;

use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\Access;
use Flex\Extensions\Catalog;
use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Extensions\DisablePackage;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\ExtensionsModule;
use Flex\Extensions\RequestInstall;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\System\Contracts\InstallationMarkerReader;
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
        $scope = $this->resolveScope();
        $user = auth()->guard()->user();
        if (! $user instanceof Principal) {
            throw new ExtensionException('forbidden', 403);
        }
        $checker = app(AccessChecker::class);
        $canInstall = $checker->allowed($user, ExtensionsModule::ENTITY_KEY, 'extensions.install')
            || $checker->allowed($user, 'sit.node', 'install');
        $canDisable = $checker->allowed($user, ExtensionsModule::ENTITY_KEY, 'extensions.disable')
            || $checker->allowed($user, 'sit.node', 'extensions_disable');
        $subject = Access::check($scope, $user, $canInstall ? 'install' : 'disable');

        $offers = [];
        foreach (Catalog::purchases($scope)->get() as $purchase) {
            $packageId = $purchase->package_id ?? null;
            if (! is_string($packageId)) {
                continue;
            }
            $grant = Catalog::grant($scope, $packageId)->first();
            $active = $grant !== null && ($grant->enabled ?? false) === true && ($grant->revoked_at ?? null) === null;
            $action = $active && $canDisable ? 'disable' : 'install';
            $purchaseDigest = is_string($purchase->receipt_digest ?? null) ? $purchase->receipt_digest : '';
            $grantDigest = $grant !== null && is_string($grant->digest ?? null) ? $grant->digest : '';
            if ($action === 'install' && (! $canInstall || ($active && $grantDigest === $purchaseDigest))) {
                continue;
            }
            $release = app()->bound(InstallationMarkerReader::class)
                ? app(InstallationMarkerReader::class)->activeRelease($scope->installationId)
                : 'b1';
            $generation = null;
            if ($action === 'disable' && app()->bound(PublicationHeadReader::class)) {
                $generation = app(PublicationHeadReader::class)->currentGeneration($scope);
            }
            $confirmation = [
                'action' => $action,
                'identity' => $user->principalId(),
                'purchase' => $purchase->entitlement_id ?? '',
                'package' => $packageId,
                'version' => $purchase->version ?? '',
                'expected' => $grant !== null && is_int($grant->grant_version ?? null) ? $grant->grant_version : 0,
                'digest' => $action === 'disable' ? $grantDigest : $purchaseDigest,
                'release' => $release ?? 'b1',
                'generation' => $generation,
                'operation' => (string) Str::uuid(),
            ];
            $offers[] = [$purchase, $action, Crypt::encryptString(json_encode($confirmation, JSON_THROW_ON_ERROR))];
        }
        $requests = DB::table('ext_requests')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('subject_id', $subject)
            ->latest('available_at')
            ->limit(20)
            ->get(['operation_key', 'stage', 'error_code']);

        return response()->view(
            'extensions::purchases',
            ['site' => $scope, 'offers' => $offers, 'requests' => $requests],
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    public function submit(Request $request, string $action): Response
    {
        $scope = $this->resolveScope();
        $user = auth()->guard()->user();
        $actor = $user instanceof Principal ? $user : null;
        Access::check($scope, $actor, $action === 'install' ? 'install' : 'disable');
        $token = $request->input('confirmation');
        if (array_diff(array_keys($request->all()), ['confirmation', '_token']) !== []
            || ! is_string($token) || strlen($token) > 4096) {
            throw new ExtensionException('invalid', 422);
        }
        try {
            $input = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $e) {
            throw new ExtensionException('invalid', 422, previous: $e);
        }
        if (! is_array($input)) {
            throw new ExtensionException('invalid', 422);
        }
        /** @var array<string, mixed> $input */
        if ($action === 'install') {
            app(RequestInstall::class)->handle($scope, $actor, $input);
        } else {
            $disabler = app()->bound(DisablePackageAction::class)
                ? app(DisablePackageAction::class)
                : app(DisablePackage::class);
            $disabler->handle($scope, $actor, $input);
        }

        return $this->index();
    }

    private function resolveScope(): ExecutionContext
    {
        if (app()->bound(ExecutionContext::class)) {
            return app(ExecutionContext::class);
        }

        throw new ExtensionException('forbidden', 403);
    }
}
