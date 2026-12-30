<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use InvalidArgumentException;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;

/**
 * Immutable deployed tenant binding for a single-tenant-bound HTTP/worker cell process.
 */
final readonly class CellTenantBinding
{
    public const string DEFAULT_PROFILE = 'laravel-scoped';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        public string $accountId,
        public string $incarnation,
        public string $resourceRef,
        public string $recoveryGeneration,
    ) {
        if (preg_match(self::UUID_PATTERN, $accountId) !== 1) {
            throw new InvalidArgumentException('Cell tenant accountId must be a valid UUID.');
        }
        foreach ([$incarnation, $resourceRef, $recoveryGeneration] as $field) {
            if ($field === '' || strlen($field) > 256 || preg_match('/[\x00-\x1f\x7f]/', $field) === 1) {
                throw new InvalidArgumentException('Cell tenant binding fields must be non-empty printable strings.');
            }
        }
    }

    /** Do not mix values from a partial service-specific binding with the default cell binding. */
    public static function fromEnvironment(string ...$prefixes): ?self
    {
        foreach ($prefixes as $prefix) {
            $raw = [
                'account_id' => getenv($prefix.'ACCOUNT_ID'),
                'incarnation' => getenv($prefix.'TENANT_INCARNATION'),
                'resource_ref' => getenv($prefix.'TENANT_RESOURCE_REF'),
                'recovery_generation' => getenv($prefix.'TENANT_RECOVERY_GENERATION'),
            ];
            if (array_filter($raw, static fn ($value) => $value !== false && $value !== '') !== []) {
                return self::fromArray($raw);
            }
        }

        return null;
    }

    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }
        $accountId = $data['account_id'] ?? null;
        $incarnation = $data['incarnation'] ?? null;
        $resourceRef = $data['resource_ref'] ?? null;
        $recoveryGeneration = $data['recovery_generation'] ?? null;
        if (! is_string($accountId) || ! is_string($incarnation)
            || ! is_string($resourceRef) || ! is_string($recoveryGeneration)) {
            return null;
        }

        try {
            return new self($accountId, $incarnation, $resourceRef, $recoveryGeneration);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function toSelection(string $profileId = self::DEFAULT_PROFILE): Selection
    {
        return Selection::tenant(
            new IsolationIdentity('account', $this->accountId),
            new ProfileRef($profileId, 1),
            [],
            new BindingExpectation($this->resourceRef, $this->incarnation, $this->recoveryGeneration),
        );
    }
}
