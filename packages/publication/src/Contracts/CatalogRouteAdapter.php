<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

/**
 * Pure publication port for verifying external catalog/product routes.
 * Pure CMS has no store catalog dependency; Store or test fixtures bind an adapter matching UrlRoutes.
 */
interface CatalogRouteAdapter
{
    /**
     * Returns all known slugs (canonical + retired redirects) for a catalog entity in site channel & locale.
     *
     * @return list<array{slug: string, isCanonical: bool, entityId: string}>
     */
    public function forEntity(object $scope, string $entityType, string $entityId, string $locale): array;

    /**
     * Returns canonical slug for an entity, or null if absent.
     *
     * @return ?array{slug: string, entityId: string}
     */
    public function findCanonical(object $scope, string $entityType, string $entityId, string $locale): ?array;

    /**
     * Resolves a catalog slug into canonical or redirect target, or null if unknown.
     *
     * @return ?array{kind: string, slug: string, canonicalSlug: string, entityId: string}
     */
    public function resolve(object $scope, string $slug, string $locale): ?array;
}
