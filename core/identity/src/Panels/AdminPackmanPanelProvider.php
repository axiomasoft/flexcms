<?php

declare(strict_types=1);

namespace Flex\Identity\Panels;

use Flex\Identity\Models\StaffUser;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider;

final class AdminPackmanPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'admin';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Admin')
            ->default()
            ->for(StaffUser::class, guard: StaffUser::AUTH_GUARD);
    }
}
