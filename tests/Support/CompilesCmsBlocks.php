<?php

declare(strict_types=1);

namespace Tests\Support;

use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;
use Illuminate\Support\Facades\Artisan;

/** Keep shipped theme pins and provider registration identical to the assembled application. */
trait CompilesCmsBlocks
{
    private function compileCmsBlocks(string $directory): void
    {
        $this->app->instance(BlockReleases::class, new BlockReleases(
            $directory.'/releases',
            $directory.'/views',
            $directory.'/assets',
            basePath: $this->app->basePath(),
        ));
        self::assertSame(0, Artisan::call('flex:blocks:compile', ['release' => 'r1']), Artisan::output());
        self::assertSame('r1', $this->app->make(BlockRegistry::class)->releaseId);
    }
}
