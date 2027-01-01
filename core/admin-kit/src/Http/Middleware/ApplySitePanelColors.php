<?php

declare(strict_types=1);

namespace Flex\AdminKit\Http\Middleware;

use Closure;
use Filament\Support\Facades\FilamentColor;
use Flex\AdminKit\Data\PanelBrand;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Panels\Support\ThemeColorSanitizer;
use Flex\Panels\Support\ThemeplyOklchPalette;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dynamically registers sanitized per-site Filament palette tokens via
 * `FilamentColor::register()` on each request (ADR-007, K10).
 */
final readonly class ApplySitePanelColors
{
    public function __construct(
        private PanelBrand $brand,
        private ContextStateHolder $contexts,
        private CascadeSettingsStore $settings,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Resolve on every request. A long-lived worker can switch sites between requests.
        $color = $this->brand->color;
        $context = $this->contexts->current();
        if ($context instanceof ExecutionContext) {
            $value = $this->settings->get(
                namespace: 'theme',
                settingKey: 'primaryColor',
                tenantId: $context->tenantId,
                scopeId: $context->scope->scopeId,
            );
            if (is_string($value)) {
                $color = ThemeColorSanitizer::sanitize($value, $color);
            }
        }
        FilamentColor::register(ThemeplyOklchPalette::colors($color));

        return $next($request);
    }
}
