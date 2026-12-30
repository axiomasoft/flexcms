<?php

declare(strict_types=1);

namespace FlexCMS\Sdk;

use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Entity\EntityTypeContributor;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Settings\ModuleSettingsContributor;

/**
 * Single declarative registration contract for every first-party module.
 *
 * Implementations perform zero runtime reflection and zero I/O:
 * every method returns constant, declarative data.
 */
interface ModuleContract
{
    /**
     * Kebab-case module slug (e.g. `content`, `forms`).
     */
    public function moduleSlug(): string;

    /**
     * Optional topological hint naming the preferred home app slug, or null.
     */
    public function homeApp(): ?string;

    /**
     * Composer package name (e.g. `flexcms/content`).
     */
    public function composerPackage(): string;

    /**
     * PostgreSQL schemas exclusively owned by this module (one schema = one owner).
     *
     * @return list<string>
     */
    public function ownedSchemas(): array;

    /**
     * Scenario classes (`*Action` / `*Query`) carrying `#[Operation]` attributes.
     *
     * @return list<class-string>
     */
    public function operationClasses(): array;

    /**
     * Outbox event consumers contributed by this module.
     *
     * @return list<ConsumerRegistration>
     */
    public function eventConsumers(): array;

    /**
     * Optional Laravel service provider class wired by app bootstrap, or null.
     *
     * @return class-string|null
     */
    public function serviceProviderClass(): ?string;

    /**
     * Entity type contributors registered in the compiled entity type registry.
     *
     * @return list<class-string<EntityTypeContributor>>
     */
    public function entityTypeContributors(): array;

    /**
     * Permission catalog contributors registered in the unified permission catalog.
     *
     * @return list<class-string<PermissionCatalogContributor>>
     */
    public function permissionCatalogContributors(): array;

    /**
     * Declarative module settings contributors.
     *
     * @return list<class-string<ModuleSettingsContributor>>
     */
    public function settingsContributors(): array;

    /**
     * Declarative unified shell UI placements.
     *
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;

    /**
     * Declarative UI slot contributions mounted by host panels.
     *
     * @return list<object>
     */
    public function slotContributions(): array;

    /**
     * Declarative admin asset descriptors registered by the module.
     *
     * @return list<object>
     */
    public function adminAssets(): array;
}
