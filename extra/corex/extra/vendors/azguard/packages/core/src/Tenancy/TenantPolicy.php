<?php

declare(strict_types=1);

namespace AzGuard\Tenancy;

use AzGuard\Contracts\Tenancy\TenantDirectory;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Roles\BaseRole;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;

/**
 * The tenant boundary of a panel. Required tenants also require active membership by default.
 */
#[Api(since: '1.0')]
final class TenantPolicy
{
    /** @var list<class-string<BaseRole>> */
    private array $globalRoles = [];

    /** @var class-string<TenantDirectory>|null */
    private ?string $directory = null;

    /** @param TenantMembership|class-string<TenantMembership>|null $membership */
    private function __construct(
        private readonly TenantMode $mode,
        private readonly ?ModelTenantDefinition $definition,
        private TenantMembership|string|null $membership,
    ) {}

    public static function none(): self
    {
        return new self(mode: TenantMode::None, definition: null, membership: null);
    }

    /** @param class-string<Model>|ModelTenantDefinition $tenant */
    public static function required(string|ModelTenantDefinition $tenant): self
    {
        return new self(
            mode: TenantMode::Required,
            definition: is_string($tenant) ? ModelTenantDefinition::make($tenant) : $tenant,
            membership: TenantMembership::class,
        );
    }

    /** @param TenantMembership|class-string<TenantMembership> $membership */
    public function requireMembership(TenantMembership|string $membership = TenantMembership::class): self
    {
        if (is_string($membership)) {
            $membership = $this->membershipClass($membership);
        }

        $copy = clone $this;
        $copy->membership = $membership;

        return $copy;
    }

    /** @param class-string<TenantDirectory> $directory */
    public function directory(string $directory): self
    {
        $validated = $this->directoryType($directory);

        $copy = clone $this;
        $copy->directory = $validated;

        return $copy;
    }

    /** @param list<class-string<BaseRole>> $roles */
    public function allowGlobalRoles(array $roles): self
    {
        foreach ($this->untrusted($roles) as $role) {
            if (! is_string($role) || ! is_subclass_of($role, BaseRole::class)) {
                throw new DefinitionException('Global tenant roles must extend '.BaseRole::class.'.');
            }
        }

        $copy = clone $this;
        $copy->globalRoles = array_values(array_unique($roles));

        return $copy;
    }

    /** @return class-string<TenantMembership> */
    private function membershipClass(string $class): string
    {
        if (! is_a($class, TenantMembership::class, true)) {
            throw new DefinitionException('Tenant membership must implement '.TenantMembership::class.'.');
        }

        return $class;
    }

    /** @return class-string<TenantDirectory> */
    private function directoryType(string $class): string
    {
        if (! is_a($class, TenantDirectory::class, true)) {
            throw new DefinitionException('Tenant directory must implement '.TenantDirectory::class.'.');
        }

        return $class;
    }

    /** @param array<mixed> $roles
     * @return array<mixed>
     */
    private function untrusted(array $roles): array
    {
        return $roles;
    }

    public function mode(): TenantMode
    {
        return $this->mode;
    }

    public function definition(): ?ModelTenantDefinition
    {
        return $this->definition;
    }

    /** @return TenantMembership|class-string<TenantMembership>|null */
    public function membership(): TenantMembership|string|null
    {
        return $this->membership;
    }

    /** @return class-string<TenantDirectory>|null */
    public function directoryClass(): ?string
    {
        return $this->directory;
    }

    /** @return list<class-string<BaseRole>> */
    public function globalRoles(): array
    {
        return $this->globalRoles;
    }
}
