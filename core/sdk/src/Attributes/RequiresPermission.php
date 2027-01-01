<?php

declare(strict_types=1);

namespace Flex\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Declares a permission guard (`<domain>.[<group>.]<resource>.<action>`) of an operation.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RequiresPermission
{
    public const string PERMISSION_KEY_PATTERN = '/^[a-z][a-z0-9_]{1,31}(?:\.[a-z][a-z0-9_]{1,47}){1,2}\.[a-z][a-z0-9_]{1,31}$/D';

    private const string RESOURCE_PARAM_PATTERN = '/^[a-z][A-Za-z0-9_]{0,63}$/D';

    private const string ENTITY_TYPE_PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_-]{0,63}$/D';

    /**
     * @throws InvalidArgumentException when the permission declaration is malformed
     */
    public function __construct(
        public string $permissionKey,
        public ?string $resourceParam = null,
        public ?string $entityType = null,
    ) {
        if (preg_match(self::PERMISSION_KEY_PATTERN, $permissionKey) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresPermission key "%s" must match <domain>.[<group>.]<resource>.<action> in lowercase snake_case.',
                $permissionKey,
            ));
        }

        if ($resourceParam !== null && preg_match(self::RESOURCE_PARAM_PATTERN, $resourceParam) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresPermission resourceParam "%s" must be an input property name.',
                $resourceParam,
            ));
        }

        if ($entityType !== null && preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresPermission entityType "%s" must match <domain>.<entity>.',
                $entityType,
            ));
        }
    }
}
