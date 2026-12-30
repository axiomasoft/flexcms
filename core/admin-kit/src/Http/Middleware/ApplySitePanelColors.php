<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Http\Middleware;

use Closure;
use Filament\Support\Facades\FilamentColor;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Panels\Support\ThemeColorSanitizer;
use FlexCMS\Panels\Support\ThemeplyOklchPalette;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dynamically registers sanitized per-site Filament palette tokens via
 * `FilamentColor::register()` on each request (ADR-007, K10).
 */
final readonly class ApplySitePanelColors
{
    /** @param (Closure(Request): ?string)|null $colorResolver */
    public function __construct(
        private ?Closure $colorResolver = null,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $rawColor = $this->resolvePrimaryColor($request);
        $sanitized = $rawColor !== null ? ThemeColorSanitizer::sanitize($rawColor) : null;

        FilamentColor::register(ThemeplyOklchPalette::colors($sanitized));

        return $next($request);
    }

    private function resolvePrimaryColor(Request $request): ?string
    {
        if ($this->colorResolver instanceof Closure) {
            return ($this->colorResolver)($request);
        }

        if (function_exists('app') && app()->bound(CascadeSettingsStore::class) && app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
            $val = app(CascadeSettingsStore::class)->get(
                namespace: 'theme',
                settingKey: 'primaryColor',
                tenantId: $ctx->tenantId,
                scopeId: $ctx->scope->scopeId,
            );
            if (is_string($val) && $val !== '') {
                return $val;
            }
        }

        if (function_exists('app') && app()->bound('config')) {
            $cfg = app('config')->get('flexcms.brand_color');
            if (is_string($cfg) && $cfg !== '') {
                return $cfg;
            }
        }

        return null;
    }
}
