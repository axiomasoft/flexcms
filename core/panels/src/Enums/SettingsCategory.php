<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Enums;

enum SettingsCategory: string
{
    case General = 'general';
    case Domains = 'domains';
    case Localization = 'localization';
    case Seo = 'seo';
    case Mail = 'mail';
    case Security = 'security';

    public function label(): string
    {
        return match ($this) {
            self::General => 'General',
            self::Domains => 'Domains',
            self::Localization => 'Localization',
            self::Seo => 'SEO',
            self::Mail => 'Mail',
            self::Security => 'Security',
        };
    }
}
