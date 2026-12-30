<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use Closure;
use Filament\Actions\Action;

/**
 * Helper constructing CSP-safe slide-over panels without `@island` directives (K10).
 */
final class FlexSlideOver
{
    /**
     * @param  list<mixed>  $schema
     * @param  (Closure(array<string, mixed>): mixed)|null  $handler
     */
    public static function action(
        string $name,
        string $label,
        array $schema = [],
        ?Closure $handler = null,
    ): Action {
        $action = Action::make($name)
            ->label($label)
            ->slideOver();

        if ($schema !== []) {
            $action->schema($schema);
        }

        if ($handler instanceof Closure) {
            $action->action($handler);
        }

        return $action;
    }
}
