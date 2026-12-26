<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider;

final class AdminPanel extends PanelProvider
{
    public static function getId(): string
    {
        return 'admin';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->label('Sites')->entry('sit.node.panel');
    }
}
