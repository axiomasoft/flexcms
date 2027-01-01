<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Exceptions\ContentException;
use Illuminate\Support\Str;

/** The independent SEO operation accepts clears and additional social metadata. */
enum PageSeoInput
{
    case Metadata;
    case Slot;

    /** @phpstan-assert string|bool|null $value */
    public function assertValid(string|int $field, mixed $value): void
    {
        $slot = $this === self::Slot;
        $valid = match ($field) {
            'title' => self::text($value, PageMetadataInput::TITLE_LIMIT, $slot),
            'description' => self::text($value, PageMetadataInput::DESCRIPTION_LIMIT, $slot),
            'index' => is_bool($value),
            'canonical', 'ogImage' => self::text($value, $slot ? null : 512),
            'robots' => self::text($value, $slot ? null : 64),
            'ogImageId' => $value === null || (is_string($value) && ($slot
                ? $value === '' || Str::isUuid($value)
                : preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', $value) === 1)),
            'ogTitle', 'ogDescription', 'ogType', 'twitterCard' => $slot && self::text($value, null),
            default => false,
        };
        if (! $valid) {
            throw new ContentException('invalid_seo', 422, 'Invalid page SEO field.', [['field' => 'seo.'.$field, 'code' => 'invalid_seo']]);
        }
    }

    private static function text(mixed $value, ?int $limit, bool $nullable = true): bool
    {
        if ($value === null) {
            return $nullable;
        }

        return is_string($value) && ! str_contains($value, "\0") && ($limit === null || mb_strlen($value) <= $limit);
    }
}
