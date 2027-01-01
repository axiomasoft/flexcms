<?php

declare(strict_types=1);

namespace Flex\Panels\Widgets;

use AzGuard\Filament\Concerns\AuthorizesWidget;
use Closure;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\View\View;
use Throwable;

abstract class SafeWidgetBoundary extends Widget
{
    use AuthorizesWidget;

    #[\Override]
    protected static bool $isLazy = false;

    public bool $degraded = false;

    public ?string $degradedMessage = null;

    /**
     * Livewire 4 component exception hook isolating widget failures into a Degraded Card.
     *
     * @param  Closure(): void  $stopPropagation
     */
    public function exception(Throwable $e, Closure $stopPropagation): void
    {
        $this->degraded = true;
        $this->degradedMessage = 'Widget temporarily unavailable.';
        $stopPropagation();

        if (function_exists('app') && app()->bound(ExceptionHandler::class)) {
            report($e);
        }
    }

    /**
     * @param  Closure(): View  $render
     */
    protected function renderSafe(Closure $render): View
    {
        if ($this->degraded) {
            return $this->degradedView();
        }

        try {
            return $render();
        } catch (Throwable $e) {
            $this->degraded = true;
            $this->degradedMessage = 'Widget temporarily unavailable.';
            if (function_exists('app') && app()->bound(ExceptionHandler::class)) {
                report($e);
            }

            return $this->degradedView();
        }
    }

    protected function degradedView(): View
    {
        /** @var view-string $viewName */
        $viewName = 'flex-panels::widgets.safe-widget-boundary';

        return view($viewName, [
            'degradedMessage' => $this->degradedMessage ?? 'Widget temporarily unavailable.',
            'widgetName' => class_basename(static::class),
        ]);
    }
}
