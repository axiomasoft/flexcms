<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

final class FlexSavedViewBar extends Component
{
    /**
     * @param  list<array{id: string, label: string}>  $presets
     */
    public function __construct(
        public readonly array $presets = [],
        public readonly ?string $activeId = null,
    ) {}

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'flex-admin-kit::components.saved-view-bar';

        return view($view);
    }
}
