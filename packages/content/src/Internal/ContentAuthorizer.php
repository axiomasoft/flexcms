<?php

declare(strict_types=1);

namespace FlexCMS\Content\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/**
 * Single authorization gate for CMS Content operations (C2).
 * Always enforces active SiteScope, fresh staff membership, CoreX AccessChecker rights,
 * and denies publish/ungranted actions by default.
 */
final class ContentAuthorizer
{
    public function assertAllowed(
        SiteScope $scope,
        Viewer $viewer,
        string $action,
        ?string $nodeId = null,
        ?string $fieldId = null,
    ): SiteUser {
        $boundScope = app()->bound(SiteScope::class) ? app(SiteScope::class) : null;
        $boundViewer = app()->bound(Viewer::class) ? app(Viewer::class) : null;
        if (! $boundScope instanceof SiteScope || ! $boundScope->equals($scope) || ! $boundViewer instanceof Viewer || ! $boundViewer->equals($viewer)) {
            throw new ContentException('hidden', 404, 'SiteScope binding mismatch.');
        }

        try {
            app(ResolveSite::class)->assertCurrent($scope);
        } catch (Denied $e) {
            $code = $e->getCode();
            throw new ContentException($e->getMessage(), $code !== 0 ? $code : 403, 'Site scope is no longer current.', previous: $e);
        }

        if (! app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            throw new ContentException('forbidden', 403, 'Sites module is inactive.');
        }

        if ($viewer->kind() === ViewerKind::Guest) {
            throw new ContentException('forbidden', 403, 'Guest cannot perform editorial content actions.');
        }

        try {
            if (! $viewer->equals(Viewer::authenticated($scope))) {
                throw new ContentException('forbidden', 403, 'Viewer principal does not match authenticated site member.');
            }
        } catch (Denied $e) {
            $code = $e->getCode();
            throw new ContentException($e->getMessage(), $code !== 0 ? $code : 403, 'Membership verification failed.', previous: $e);
        }

        $principal = SiteUser::fromGuard();
        if (! $principal instanceof SiteUser || ! $principal->scope->equals($scope)) {
            throw new ContentException('forbidden', 403, 'Authenticated principal does not belong to current site.');
        }

        $checker = app(AccessChecker::class);
        $coreAction = match ($action) {
            'preview' => 'preview',
            'read' => 'read',
            'write', 'seal', 'section_write' => 'write',
            'publish' => 'publish',
            'panel' => 'panel',
            default => $action,
        };
        if (! $checker->allowed($principal, SitesModule::NODE, $coreAction)) {
            $target = $nodeId !== null
                ? ($fieldId !== null ? " on '{$nodeId}.{$fieldId}'" : " on '{$nodeId}'")
                : '';
            throw new ContentException('forbidden', 403, "Action '{$action}'{$target} is denied for principal.");
        }

        return $principal;
    }

    public function can(
        SiteScope $scope,
        Viewer $viewer,
        string $action,
        ?string $nodeId = null,
        ?string $fieldId = null,
    ): bool {
        try {
            $this->assertAllowed($scope, $viewer, $action, $nodeId, $fieldId);

            return true;
        } catch (ContentException) {
            return false;
        }
    }
}
