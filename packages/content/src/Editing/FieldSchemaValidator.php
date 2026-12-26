<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\ImageUse;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Exceptions\ContentException;

/**
 * Validates field values strictly according to compiled block field schemas without coercion.
 */
final class FieldSchemaValidator
{
    /**
     * @param  array<string, mixed>  $spec
     */
    public static function accepts(array $spec, mixed $value): bool
    {
        $type = (string) ($spec['type'] ?? '');
        $nullable = (bool) ($spec['nullable'] ?? false);
        $required = (bool) ($spec['required'] ?? false);

        if ($value === null) {
            return $nullable || ($type === 'image-use' && ! $required) || ($type === 'link' && ! $required);
        }

        return match ($type) {
            'text' => self::acceptsText($spec, $value),
            'integer' => self::acceptsInteger($spec, $value),
            'boolean' => is_bool($value),
            'choice' => is_string($value) && in_array($value, (array) ($spec['values'] ?? []), true),
            'list' => self::acceptsList($spec, $value),
            'image-use' => self::acceptsImageUse($value),
            'link' => self::acceptsLink($value),
            default => false,
        };
    }

    /** @param array<string, mixed> $spec */
    private static function acceptsText(array $spec, mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        if (self::containsForbiddenCode($value)
            || preg_match('/<\/?[a-zA-Z!][^>]*>/u', $value) === 1
            || preg_match('/@(include(?:if|when|unless|first)?|each|inject|extends|section|yield|foreach|for|while|if|endif|endforeach)\b/i', $value) === 1
            || str_contains($value, '{{') || str_contains($value, '{!!')) {
            return false;
        }
        $required = (bool) ($spec['required'] ?? false);
        if ($required && trim($value) === '') {
            return false;
        }
        $max = isset($spec['max']) ? (int) $spec['max'] : 4000;
        if (mb_strlen($value) > $max) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $spec */
    private static function acceptsInteger(array $spec, mixed $value): bool
    {
        if (! is_int($value)) {
            return false;
        }
        if (array_key_exists('min', $spec) && $value < (int) $spec['min']) {
            return false;
        }
        if (array_key_exists('max', $spec) && $value > (int) $spec['max']) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $spec */
    private static function acceptsList(array $spec, mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        $maxItems = isset($spec['maxItems']) ? (int) $spec['maxItems'] : 100;
        if (count($value) > $maxItems) {
            return false;
        }
        $seenKeys = [];
        $itemKeyField = isset($spec['itemKey']) && is_string($spec['itemKey']) ? $spec['itemKey'] : null;
        foreach ($value as $item) {
            if ($itemKeyField !== null) {
                if (! is_array($item) || ! is_string($item[$itemKeyField] ?? null) || trim($item[$itemKeyField]) === '') {
                    return false;
                }
                $k = $item[$itemKeyField];
                if (isset($seenKeys[$k])) {
                    return false;
                }
                $seenKeys[$k] = true;
            }
            if (is_string($item) && self::containsForbiddenCode($item)) {
                return false;
            }
            if (is_array($item)) {
                foreach ($item as $iv) {
                    if (is_string($iv) && self::containsForbiddenCode($iv)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private static function acceptsImageUse(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        try {
            $image = ImageUse::fromArray($value);

            return self::acceptsText(['max' => 512], $image->alt);
        } catch (ContentException) {
            return false;
        }
    }

    private static function acceptsLink(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        try {
            $link = InternalLink::fromArray($value);

            return self::acceptsText(['required' => true, 'max' => 120], $link->label);
        } catch (ContentException) {
            return false;
        }
    }

    public static function containsForbiddenCode(string $value): bool
    {
        $lower = strtolower($value);
        foreach (['<?php', '<?=', '<script', '</script', '@php', '@endphp', 'javascript:', 'vbscript:'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }
}
