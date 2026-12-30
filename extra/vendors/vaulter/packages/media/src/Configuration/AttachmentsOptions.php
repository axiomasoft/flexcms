<?php

declare(strict_types=1);

namespace Vaulter\Media\Configuration;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable attachment & collection behavior configuration under `vaulter-media.attachments`.
 */
#[Api(since: '1.0')]
final readonly class AttachmentsOptions
{
    #[Internal]
    public function __construct(
        public bool $deleteWithOwner = true,
        public bool $strictCollections = false,
        public bool $scanUploads = true,
        public ?int $defaultMaxFileSize = null,
    ) {}

    #[Internal]
    public static function fromArray(ConfigurationValidator $validator, mixed $raw, string $path): self
    {
        if (!is_array($raw)) {
            $validator->add(path: $path, message: 'must be an array.');

            return new self;
        }

        $validator->rejectUnknownKeys($raw, ['delete_with_owner', 'strict_collections', 'scan_uploads', 'default_max_file_size'], $path);

        $deleteWithOwner = self::parseBool($validator, $raw['delete_with_owner'] ?? true, $path.'.delete_with_owner', true);
        $strictCollections = self::parseBool($validator, $raw['strict_collections'] ?? false, $path.'.strict_collections', false);
        $scanUploads = self::parseBool($validator, $raw['scan_uploads'] ?? true, $path.'.scan_uploads', true);
        $defaultMaxFileSize = self::parseNullablePositiveInt($validator, $raw['default_max_file_size'] ?? null, $path.'.default_max_file_size');

        return new self(
            deleteWithOwner: $deleteWithOwner,
            strictCollections: $strictCollections,
            scanUploads: $scanUploads,
            defaultMaxFileSize: $defaultMaxFileSize,
        );
    }

    private static function parseBool(ConfigurationValidator $validator, mixed $value, string $path, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $validator->add(path: $path, message: 'must be a boolean.');

        return $default;
    }

    private static function parseNullablePositiveInt(ConfigurationValidator $validator, mixed $value, string $path): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) ? $value > 0 : (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/D', $value) === 1)) {
            return (int) $value;
        }

        $validator->add(path: $path, message: 'must be a positive integer or null.');

        return null;
    }
}
