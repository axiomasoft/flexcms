<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Enums;

use Filament\Navigation\NavigationGroup;
use Filament\Support\Contracts\HasLabel;

enum AdminNavGroup: string implements HasLabel
{
    case Content = 'content';
    case Store = 'store';
    case Communications = 'communications';
    case Access = 'access';
    case System = 'system';

    public function getLabel(): string
    {
        $key = 'admin.nav.'.$this->value;
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($key);
            if (is_string($translated) && $translated !== $key) {
                return $translated;
            }
        }

        return match ($this) {
            self::Content => 'Content',
            self::Store => 'Store',
            self::Communications => 'Communications',
            self::Access => 'Access',
            self::System => 'System',
        };
    }

    /** @return list<NavigationGroup> */
    public static function navigationGroups(): array
    {
        return array_map(
            static fn (self $group): NavigationGroup => NavigationGroup::make()->label($group->getLabel()),
            self::cases(),
        );
    }
}
