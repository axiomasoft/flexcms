<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Filament\Forms\Components\TextInput;
use FlexCMS\Panels\Support\ThemeColorSanitizer;
use Illuminate\Validation\ValidationException;

/**
 * CSS color token field validated strictly via `ThemeColorSanitizer::sanitize()` (K10).
 */
class ColorTokenField extends TextInput
{
    public static function make(?string $name = null): static
    {
        $field = parent::make($name ?? 'brand_color');
        $field->maxLength(80);
        $field->placeholder('oklch(0.55 0.19 258)');
        $field->dehydrateStateUsing(fn (mixed $state): ?string => $field->sanitizeOrFail($state));

        return $field;
    }

    /**
     * @throws ValidationException
     */
    public function sanitizeOrFail(mixed $state): ?string
    {
        if ($state === null || $state === '') {
            return null;
        }

        $stateKey = isset($this->container) ? ($this->getStatePath() ?? $this->getName()) : $this->getName();
        if (! is_string($state)) {
            throw ValidationException::withMessages([
                $stateKey => 'Invalid CSS color value.',
            ]);
        }

        $sanitized = ThemeColorSanitizer::sanitize($state);
        if ($sanitized === null) {
            throw ValidationException::withMessages([
                $stateKey => 'Color value must be a valid hex, rgb(), hsl(), or oklch() color.',
            ]);
        }

        return $sanitized;
    }
}
