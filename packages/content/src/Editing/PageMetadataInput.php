<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Content\Exceptions\ContentException;
use Flex\Site\Data\CmsSegment;
use Flex\Site\Exceptions\InvalidSegmentException;

/** Validate editorial input before changing a document or computing an idempotency hash. */
final readonly class PageMetadataInput
{
    public const int SLUG_LIMIT = 120;

    public const int TITLE_LIMIT = 255;

    public const int DESCRIPTION_LIMIT = 2000;

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function validate(array $changes): array
    {
        foreach (array_keys($changes) as $field) {
            if (! in_array($field, ['slug', 'seo', 'parentId'], true)) {
                throw new ContentException('unknown_field', 422, 'Unknown page metadata field.');
            }
        }
        if (array_key_exists('parentId', $changes) && $changes['parentId'] !== null
            && (! is_string($changes['parentId']) || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $changes['parentId']) !== 1)) {
            throw new ContentException('invalid_parent_id', 422, 'Parent must be a page ID or null.');
        }
        if (array_key_exists('slug', $changes)) {
            $errors = [['field' => 'slug', 'code' => 'invalid_slug']];
            if (! is_string($changes['slug']) || mb_strlen($changes['slug']) > self::SLUG_LIMIT) {
                throw new ContentException('invalid_slug', 422, 'Page slug must be a CMS segment of at most '.self::SLUG_LIMIT.' characters.', $errors);
            }
            try {
                $changes['slug'] = (new CmsSegment($changes['slug']))->value;
            } catch (InvalidSegmentException $error) {
                throw new ContentException('invalid_slug', 422, $error->getMessage(), $errors, previous: $error);
            }
        }
        if (array_key_exists('seo', $changes)) {
            $seo = StrictJsonDecoder::normalizeMap($changes['seo'], 'invalid_seo', 'SEO must be an object.');
            foreach ($seo as $field => $value) {
                $valid = match ($field) {
                    'title' => is_string($value) && mb_strlen($value) <= self::TITLE_LIMIT && ! str_contains($value, "\0"),
                    'description' => is_string($value) && mb_strlen($value) <= self::DESCRIPTION_LIMIT && ! str_contains($value, "\0"),
                    'index' => is_bool($value),
                    'canonical' => $value === null || (is_string($value) && mb_strlen($value) <= 512 && ! str_contains($value, "\0")),
                    'ogImage' => $value === null || (is_string($value) && mb_strlen($value) <= 512 && ! str_contains($value, "\0")),
                    'ogImageId' => $value === null || (is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', $value) === 1),
                    'robots' => $value === null || (is_string($value) && mb_strlen($value) <= 64 && ! str_contains($value, "\0")),
                    default => false,
                };
                if (! $valid) {
                    throw new ContentException('invalid_seo', 422, 'Invalid page SEO field.', [['field' => 'seo.'.$field, 'code' => 'invalid_seo']]);
                }
            }
            $changes['seo'] = $seo;
        }

        return $changes;
    }
}
