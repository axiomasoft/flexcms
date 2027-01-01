<?php

declare(strict_types=1);

namespace Flex\Sdk;

use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Events\ConsumerRegistration;
use Flex\Sdk\Placements\WithPlacements;

/**
 * Static module metadata consumed by host manifest compilers. Implementations
 * may describe providers and handlers without booting their applications.
 */
interface ModuleContract extends WithPlacements
{
    public function moduleSlug(): string;

    public function homeApp(): ?string;

    public function composerPackage(): string;

    /** @return list<string> PostgreSQL schemas for which the module is the sole writer */
    public function ownedSchemas(): array;

    /** @return list<class-string> */
    public function operationClasses(): array;

    /** @return list<ConsumerRegistration> */
    public function eventConsumers(): array;

    /** @return class-string|null */
    public function serviceProviderClass(): ?string;

    /** @return list<class-string<EntityTypeContributor>> */
    public function entityTypeContributors(): array;

    /** @return list<class-string<PermissionCatalogContributor>> */
    public function permissionCatalogContributors(): array;

    /** @return list<class-string> Hosts define their own setting descriptors and scope levels. */
    public function settingsContributors(): array;

    /** @return list<object> */
    public function slotContributions(): array;

    /** @return list<object> */
    public function adminAssets(): array;
}
