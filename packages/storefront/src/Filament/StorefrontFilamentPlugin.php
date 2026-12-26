<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class StorefrontFilamentPlugin implements Plugin
{
    public const string ID = 'storefront';

    public static function make(): self
    {
        return new self();
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            StoreCatalogPage::class,
            StoreOrdersPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
