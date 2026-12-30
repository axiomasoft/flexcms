<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

final class FlexEmptyState extends Component
{
    public function __construct(
        public readonly string $heading = 'No records found',
        public readonly string $description = '',
    ) {}

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'flex-admin-kit::components.empty-state';

        return view($view);
    }
}
