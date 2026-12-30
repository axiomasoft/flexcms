<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

final class FlexStatCard extends Component
{
    public function __construct(
        public readonly string $label = '',
        public readonly string $value = '',
        public readonly ?string $description = null,
    ) {}

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'flex-admin-kit::components.stat-card';

        return view($view);
    }
}
