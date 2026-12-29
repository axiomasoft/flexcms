<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Contracts;

/**
 * Read-only runtime context describing the verified host boot profile,
 * decoupling core packages from host bridge classes.
 */
interface ProfileRuntimeContext
{
    public function profile(): string;

    /** @return list<string> */
    public function providers(): array;

    /** @return array<string, class-string> */
    public function modules(): array;

    /** @return array<string, int> */
    public function schemaModules(): array;

    /** @return array<string, mixed> */
    public function release(): array;

    public function lock(): string;

    public function schemaMap(): string;

    /** @return array<string, string> */
    public function writers(): array;

    /** @return array<string, mixed> */
    public function permissions(): array;

    public function hasCapability(string $capability): bool;

    /**
     * Verifies that the booted profile plan matches the running application providers.
     */
    public function assertConsistent(): void;
}
