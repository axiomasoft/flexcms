<?php

declare(strict_types=1);

namespace FlexCMS\Blocks;

use Illuminate\Support\ServiceProvider;

final class BlocksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Stateless block package: zero runtime bindings or database access.
    }
}
