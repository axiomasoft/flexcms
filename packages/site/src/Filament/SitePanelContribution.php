<?php

declare(strict_types=1);

namespace FlexCMS\Site\Filament;

use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Data\SettingsContribution;

final class SitePanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/site',
            settings: [
                new SettingsContribution(
                    key: 'site.title',
                    category: 'general',
                    label: 'Site Title',
                    description: 'Public display name for the active site.',
                    keywords: ['name', 'brand', 'title', 'general'],
                ),
                new SettingsContribution(
                    key: 'app.url',
                    category: 'domains',
                    label: 'Canonical Application URL',
                    description: 'Locked by environment variable APP_URL.',
                    keywords: ['domain', 'url', 'host', 'app_url', 'env'],
                    envLocked: true,
                    envKey: 'APP_URL',
                    readOnly: true,
                ),
                new SettingsContribution(
                    key: 'site.default_locale',
                    category: 'localization',
                    label: 'Default Locale',
                    description: 'Primary language used for canonical routes.',
                    keywords: ['locale', 'language', 'i18n'],
                ),
                new SettingsContribution(
                    key: 'seo.robots_indexing',
                    category: 'seo',
                    label: 'Search Indexing',
                    description: 'Default robots meta indexing policy.',
                    keywords: ['seo', 'robots', 'meta', 'sitemap'],
                ),
                new SettingsContribution(
                    key: 'mail.mailer',
                    category: 'mail',
                    label: 'Mail Transport',
                    description: 'Locked by environment variable MAIL_MAILER.',
                    keywords: ['mail', 'smtp', 'mailer', 'email', 'env'],
                    envLocked: true,
                    envKey: 'MAIL_MAILER',
                    readOnly: true,
                ),
                new SettingsContribution(
                    key: 'security.session_cookie',
                    category: 'security',
                    label: 'Staff Session Cookie',
                    description: 'Locked hardened cookie name for staff guard.',
                    keywords: ['security', 'cookie', 'session', 'staff', 'env'],
                    envLocked: true,
                    envKey: 'SESSION_COOKIE',
                    value: StaffUser::SESSION_COOKIE,
                    readOnly: true,
                ),
            ],
        );
    }
}
