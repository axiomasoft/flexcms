<?php

declare(strict_types=1);

namespace App\Composition\Search;

use Illuminate\Support\ServiceProvider;

final class PublishedSearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PublishedPageSearch::class);
    }
}
