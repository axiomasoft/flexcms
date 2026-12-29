<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

/**
 * Marker interface for Eloquent models that are strictly scoped to a site
 * via a `site_id` column (independent of mass-assignment `$fillable` / `$guarded`).
 */
interface SiteScopedModel
{
    public function siteIdColumn(): string;
}
