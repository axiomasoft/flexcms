<?php

declare(strict_types=1);

namespace Flex\Sdk\Access;

use InvalidArgumentException;

/** A role preset may grant only explicit permission keys. Ownership is never seeded here. */
final readonly class RolePresetGrant
{
    private const array RESERVED_SLUGS = ['super_admin', 'account_owner'];

    private const string PRESET_SLUG_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';

    /**
     * @param  list<string>  $permissionKeys  Unique permission keys
     *
     * @throws InvalidArgumentException when the slug is malformed or reserved or a permission key is invalid
     */
    public function __construct(
        public string $presetSlug,
        public array $permissionKeys,
        public bool $assignByDefault = false,
    ) {
        if (preg_match(self::PRESET_SLUG_PATTERN, $presetSlug) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RolePresetGrant presetSlug "%s" must be lowercase snake_case.',
                $presetSlug,
            ));
        }

        if (in_array($presetSlug, self::RESERVED_SLUGS, true)) {
            throw new InvalidArgumentException(sprintf(
                'RolePresetGrant presetSlug "%s" is reserved for the host.',
                $presetSlug,
            ));
        }

        self::assertPermissionKeys($permissionKeys);
    }

    /**
     * Runtime guard: list shape and element types are re-checked beyond static typing.
     *
     * @param  array<mixed>  $permissionKeys
     */
    private static function assertPermissionKeys(array $permissionKeys): void
    {
        if (! array_is_list($permissionKeys)) {
            throw new InvalidArgumentException('RolePresetGrant permissionKeys must be a list.');
        }

        $seen = [];
        foreach ($permissionKeys as $permissionKey) {
            if (! is_string($permissionKey) || preg_match(PermissionDefinition::KEY_PATTERN, $permissionKey) !== 1) {
                throw new InvalidArgumentException('RolePresetGrant permissionKeys entries must be canonical permission keys.');
            }

            if (isset($seen[$permissionKey])) {
                throw new InvalidArgumentException(sprintf('RolePresetGrant permission key "%s" is duplicated.', $permissionKey));
            }

            $seen[$permissionKey] = true;
        }
    }
}
