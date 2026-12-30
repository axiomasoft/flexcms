<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Scope;

use InvalidArgumentException;

/**
 * Expected singleton row identity verified against public.tenant_binding inside the 1-RTT CTE.
 */
final readonly class TenantBindingExpectation
{
    public function __construct(
        public string $resourceRef,
        public string $incarnation,
        public ?string $recoveryGeneration = null,
        public string $protocol = 'tenant.binding/1',
        public string $ownerId = 'tenant-postgres',
    ) {
        self::assertNonEmptySafe($this->resourceRef, 'resourceRef');
        self::assertNonEmptySafe($this->incarnation, 'incarnation');
        self::assertNonEmptySafe($this->protocol, 'protocol');
        self::assertNonEmptySafe($this->ownerId, 'ownerId');

        if ($this->recoveryGeneration !== null) {
            self::assertNonEmptySafe($this->recoveryGeneration, 'recoveryGeneration');
        }
    }

    public function identityKey(): string
    {
        return implode("\0", [
            $this->protocol,
            $this->ownerId,
            $this->resourceRef,
            $this->incarnation,
            $this->recoveryGeneration ?? '',
        ]);
    }

    private static function assertNonEmptySafe(string $value, string $field): void
    {
        if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException(sprintf('TenantBindingExpectation::$%s must be non-empty and free of control characters.', $field));
        }
    }
}
