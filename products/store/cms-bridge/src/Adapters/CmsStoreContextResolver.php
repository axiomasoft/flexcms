<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Adapters;

use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use FlexCMS\Site\Http\ResolveSite;
use FlexStore\Core\Contracts\StoreContextResolver;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Http\Request;
use Tenant\Enums\IsolationMode;

final readonly class CmsStoreContextResolver implements StoreContextResolver
{
    public function __construct(private ResolveSite $sites) {}

    public function resolve(Request $request): array
    {
        if (app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
            $principal = app()->bound(Principal::class) ? app(Principal::class) : GuestPrincipal::instance();

            return [$ctx, $principal];
        }

        $installationId = (string) config('store.installation.installation_id', '');
        if ($installationId === '') {
            throw new StoreDenied('store', 404);
        }

        try {
            $match = $this->sites->resolve($installationId, $request->getHost(), $request->getPathInfo());
        } catch (MisdirectedHostException) {
            throw new StoreDenied('store', 404);
        }

        $epoch = (string) config('store.installation.restore_epoch', str_repeat('0', 64));
        $tenantId = (string) config('store.installation.tenant_id', $match->siteId);
        $channel = (string) config('store.channel', 'retail');

        $appId = $match->appId !== ''
            ? $match->appId
            : ExecutionContext::defaultAppIdForInstallation($match->installationId);

        $ctx = new ExecutionContext(
            installationId: $match->installationId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', $match->siteId),
            locale: $match->locale,
            channel: $channel,
            restoreEpoch: $epoch,
            appId: $appId,
        );

        return [$ctx, GuestPrincipal::instance()];
    }

    public function assertCurrent(ExecutionContext $context): void
    {
        if (! app()->bound(ExecutionContext::class) || ! app(ExecutionContext::class)->equals($context)) {
            throw new StoreDenied('store', 404);
        }
    }
}
