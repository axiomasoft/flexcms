<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Access;

use InvalidArgumentException;

/**
 * Default grants of a neutral role-template preset seeded for new accounts (SDK contract).
 *
 * Legacy hardcoded slugs (`super_admin`, `account_owner`) are rejected: ownership and super-admin
 * capabilities are never seeded through module contributors.
 */
final readonly class RolePresetGrant
{
    public const array FORBIDDEN_LEGACY_SLUGS = ['super_admin', 'account_owner'];

    private const string PRESET_SLUG_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';

    /**
     * @param  list<string>  $permissionKeys  Unique `<domain>.<resource>.<action>` keys
     *
     * @throws InvalidArgumentException when the slug is malformed/legacy or a permission key is invalid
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

        if (in_array($presetSlug, self::FORBIDDEN_LEGACY_SLUGS, true)) {
            throw new InvalidArgumentException(sprintf(
                'RolePresetGrant presetSlug "%s" is a forbidden legacy hardcoded role slug.',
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
                throw new InvalidArgumentException('RolePresetGrant permissionKeys entries must match <domain>.<resource>.<action>.');
            }

            if (isset($seen[$permissionKey])) {
                throw new InvalidArgumentException(sprintf('RolePresetGrant permission key "%s" is duplicated.', $permissionKey));
            }

            $seen[$permissionKey] = true;
        }
    }
}
