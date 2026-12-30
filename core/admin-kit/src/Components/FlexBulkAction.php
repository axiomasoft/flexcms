<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Closure;
use Filament\Actions\BulkAction;

/**
 * Standard bulk action wrapper requiring explicit confirmation for destructive actions.
 */
final class FlexBulkAction
{
    /**
     * @param  (Closure(mixed): mixed)|null  $handler
     */
    public static function make(string $name, string $label, ?Closure $handler = null, bool $destructive = false): BulkAction
    {
        $action = BulkAction::make($name)->label($label);
        if ($destructive) {
            $action->requiresConfirmation()->color('danger');
        }
        if ($handler instanceof Closure) {
            $action->action($handler);
        }

        return $action;
    }
}
