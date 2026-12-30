<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Data\SearchResultItem;

/**
 * Scope-agnostic global search provider contract (K09, ADMIN-KIT-SPEC).
 * Implementations expose separate `scopeColumn()` and `scopeId()` so SQL
 * scoping is always injected before query execution.
 */
interface ScopedSearchProvider
{
    public function id(): string;

    public function category(): string;

    public function scopeColumn(): string;

    public function scopeId(ExecutionContext $context): string;

    public function requiredPermission(): ?string;

    /**
     * @return list<SearchResultItem>
     */
    public function search(string $query, ExecutionContext $context, int $limit = 50): array;
}
