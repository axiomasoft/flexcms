<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

final class FlexDiffViewer extends Component
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function __construct(
        public readonly array $before = [],
        public readonly array $after = [],
    ) {}

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'flex-admin-kit::components.diff-viewer';

        return view($view);
    }
}
