<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Data\Data\DataScope;
use CoreX\Media\Data\MediaConversionRef;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/** Synchronous CoreX dispatch has two sealed frames (queue, conversion).
 * T03's ordinary durable frame belongs exclusively to SiteJobPayload.
 */
final readonly class ConversionAuthority implements WorkPrincipalAuthority
{
    public function __construct(private WorkPrincipalAuthority $sites) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        return $this->sites->current($context);
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        if (! $durable || ! app()->bound(MediaConversionRef::class)) {
            return $this->sites->run($scope, $context, $durable, $work);
        }
        $ref = app(MediaConversionRef::class);
        $site = app(SiteScope::class);
        if (! app(SiteDataContext::class)->matches($scope) || ! DB::table('mga_sources')->where($site->key()->columns())
            ->where('file_ref', $ref->fileId)->where('conversion_ref', $ref->id)->where('publish_allowed', true)->exists()) {
            throw new Denied('conversion_scope');
        }

        // Reauthenticate the live caller against T03 even after CoreX resets scoped services.
        return $this->sites->run($scope, $context, false, function () use ($site, $work) {
            Access::staff($site, app(Viewer::class), 'publish');

            return $work();
        });
    }
}
