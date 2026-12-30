<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

final class FlexApprovalBanner extends Component
{
    public function __construct(
        public readonly string $status = 'pending',
        public readonly string $message = '',
    ) {}

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'flex-admin-kit::components.approval-banner';

        return view($view);
    }
}
