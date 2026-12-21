<?php

declare(strict_types=1);

namespace FlexCMS\Content\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Content\ContentModule;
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
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
            throw new ContentException('hidden', 404, 'SiteScope binding mismatch.');
        }

        try {
            app(ResolveSite::class)->assertCurrent($scope);
        } catch (Denied $e) {
            throw new ContentException($e->getMessage(), $e->getCode() ?: 403, 'Site scope is no longer current.', previous: $e);
        }

        if (!app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            throw new ContentException('forbidden', 403, 'Sites module is inactive.');
        }

        if ($viewer->kind() === ViewerKind::Guest) {
            throw new ContentException('forbidden', 403, 'Guest cannot perform editorial content actions.');
        }

        try {
            if ($viewer != Viewer::authenticated($scope)) {
                throw new ContentException('forbidden', 403, 'Viewer principal does not match authenticated site member.');
            }
        } catch (Denied $e) {
            throw new ContentException($e->getMessage(), $e->getCode() ?: 403, 'Membership verification failed.', previous: $e);
        }

        $principal = auth()->user();
        if (!$principal instanceof SiteUser || $principal->scope != $scope) {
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
        if (!$checker->allowed($principal, SitesModule::NODE, $coreAction)) {
            throw new ContentException('forbidden', 403, "Action '{$action}' is denied for principal.");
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
