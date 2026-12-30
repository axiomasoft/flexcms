<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registries;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Contracts\ScopedSearchProvider;
use FlexCMS\Panels\Data\SearchResultItem;

/**
 * Open registry of scope-agnostic search providers (K09, ADMIN-KIT-SPEC).
 */
final class SearchProviderRegistry
{
    /** @var array<string, ScopedSearchProvider> */
    private array $providers = [];

    public function register(ScopedSearchProvider $provider): self
    {
        $this->providers[$provider->id()] = $provider;

        return $this;
    }

    public function has(string $id): bool
    {
        return isset($this->providers[$id]);
    }

    public function get(string $id): ?ScopedSearchProvider
    {
        return $this->providers[$id] ?? null;
    }

    /**
     * @return list<ScopedSearchProvider>
     */
    public function all(): array
    {
        return array_values($this->providers);
    }

    /**
     * @param  (callable(string): bool)|null  $permissionChecker
     * @return array<string, list<SearchResultItem>>
     */
    public function search(
        string $query,
        ExecutionContext $context,
        int $limitPerProvider = 50,
        ?callable $permissionChecker = null,
    ): array {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return [];
        }

        /** @var array<string, list<SearchResultItem>> $grouped */
        $grouped = [];
        foreach ($this->providers as $provider) {
            $permission = $provider->requiredPermission();
            if ($permission !== null && $permissionChecker !== null && ! $permissionChecker($permission)) {
                continue;
            }

            $results = $provider->search($trimmed, $context, $limitPerProvider);
            if ($results === []) {
                continue;
            }

            $category = $provider->category();
            if (! isset($grouped[$category])) {
                $grouped[$category] = [];
            }
            array_push($grouped[$category], ...$results);
        }

        return $grouped;
    }
}
