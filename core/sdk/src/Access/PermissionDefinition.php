<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Access;

use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use InvalidArgumentException;

/**
 * One permission contributed to the pluggable permission catalog (SDK contract).
 *
 * Canonical 3-segment key `<domain>.<resource>.<action>` (e.g. `sales.deals.read`).
 */
final readonly class PermissionDefinition
{
    public const string KEY_PATTERN = RequiresPermission::PERMISSION_KEY_PATTERN;

    private const string SCOPE_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

    /**
     * @param  list<string>  $supportedScopes  Unique assignment scopes (e.g. `account`, `company`, `department`, `resource`)
     *
     * @throws InvalidArgumentException when the key, domain, texts, scopes or app slot are invalid
     */
    public function __construct(
        public string $key,
        public string $domain,
        public string $title,
        public string $description,
        public array $supportedScopes = ['account', 'company', 'department', 'resource'],
        public ?string $requiredAppSlot = null,
        public bool $sensitive = false,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'PermissionDefinition key "%s" must match <domain>.<resource>.<action> in lowercase snake_case.',
                $key,
            ));
        }

        if (explode('.', $key, 2)[0] !== $domain) {
            throw new InvalidArgumentException(sprintf(
                'PermissionDefinition domain "%s" must equal the first segment of key "%s".',
                $domain,
                $key,
            ));
        }

        if (trim($title) === '' || trim($description) === '') {
            throw new InvalidArgumentException('PermissionDefinition title and description must not be empty.');
        }

        self::assertScopes($supportedScopes);

        if ($requiredAppSlot !== null && preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'PermissionDefinition requiredAppSlot "%s" must match (plan|app|addon|pack):<slug> (CF-12).',
                $requiredAppSlot,
            ));
        }
    }

    /**
     * Runtime guard: list shape and element types are re-checked beyond static typing.
     *
     * @param  array<mixed>  $scopes
     */
    private static function assertScopes(array $scopes): void
    {
        if ($scopes === [] || ! array_is_list($scopes)) {
            throw new InvalidArgumentException('PermissionDefinition supportedScopes must be a non-empty list.');
        }

        $seen = [];
        foreach ($scopes as $scope) {
            if (! is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
                throw new InvalidArgumentException('PermissionDefinition supportedScopes entries must be lowercase snake_case.');
            }

            if (isset($seen[$scope])) {
                throw new InvalidArgumentException(sprintf('PermissionDefinition scope "%s" is duplicated.', $scope));
            }

            $seen[$scope] = true;
        }
    }
}
