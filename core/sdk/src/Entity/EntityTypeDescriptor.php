<?php

declare(strict_types=1);

namespace Flex\Sdk\Entity;

use Flex\Sdk\Attributes\RequiresEntitlement;
use InvalidArgumentException;

/** A single application owns each entity type and its schema-qualified table. */
final readonly class EntityTypeDescriptor
{
    private const string OWNER_APP_PATTERN = '/^[a-z][a-z0-9_-]{1,31}$/D';

    private const string QUALIFIED_TABLE_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';

    /**
     * @param  array<string, mixed>  $extensions
     *
     * @throws InvalidArgumentException when the owner app, table, display name, app slot or extensions map is invalid
     */
    public function __construct(
        public EntityTypeKey $typeKey,
        public string $ownerApp,
        public string $qualifiedTable,
        public string $displayName,
        public RetentionProfile $retentionProfile,
        public bool $supportsBoards = false,
        public bool $supportsSavedViews = false,
        public ?string $requiredAppSlot = null,
        public array $extensions = [],
    ) {
        if (preg_match(self::OWNER_APP_PATTERN, $ownerApp) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor ownerApp "%s" must be a canonical lowercase app slug.',
                $ownerApp,
            ));
        }

        if (preg_match(self::QUALIFIED_TABLE_PATTERN, $qualifiedTable) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor qualifiedTable "%s" must match <schema>.<table>.',
                $qualifiedTable,
            ));
        }

        if (trim($displayName) === '') {
            throw new InvalidArgumentException('EntityTypeDescriptor displayName must not be empty.');
        }

        if ($requiredAppSlot !== null && preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeDescriptor requiredAppSlot "%s" must match (plan|app|addon|pack):<slug>.',
                $requiredAppSlot,
            ));
        }

        self::assertExtensions($extensions);
    }

    /** @param array<array-key, mixed> $extensions */
    private static function assertExtensions(array $extensions): void
    {
        foreach ($extensions as $key => $_) {
            if (! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('EntityTypeDescriptor extensions must use non-empty string keys.');
            }
        }
    }
}
