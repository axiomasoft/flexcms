<?php

declare(strict_types=1);

namespace Tests\Performance;

use AzGuard\AzGuard;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\BaseRole;
use Flex\Site\Scopes\SiteAssignmentScope;
use Illuminate\Foundation\Application;

#[Role('browser-editor')]
final class EditorRole extends BaseRole
{
    public static function register(Application $app): void
    {
        $app->booting(static function () use ($app): void {
            $app->make(AzGuard::class)->configurePanel(
                'admin',
                static fn (PanelBuilder $panel): PanelBuilder => $panel->roles([self::class]),
            );
        });
    }

    public function permissions(): array
    {
        return ['pages.dashboard', 'pages.view_any', 'pages.view', 'pages.update', 'cms.document.read', 'cms.document.preview', 'cms.document.panel', 'seo.meta.edit'];
    }

    public function scopes(): array
    {
        return [SiteAssignmentScope::class];
    }
}
