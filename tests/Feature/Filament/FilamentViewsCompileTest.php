<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use PHPUnit\Framework\TestCase;

final class FilamentViewsCompileTest extends TestCase
{
    public function test_all_new_filament_blade_views_compile_and_lint_cleanly(): void
    {
        $root = dirname(__DIR__, 3);
        $views = [
            'app/Filament/views/filament/widgets/site-overview-widget.blade.php',
            'core/panels/resources/views/pages/flex-dashboard.blade.php',
            'core/panels/resources/views/pages/settings-overview.blade.php',
            'core/panels/resources/views/widgets/safe-widget-boundary.blade.php',
            'packages/content/resources/views/filament/pages-page.blade.php',
            'packages/content/resources/views/filament/page-editor-page.blade.php',
            'packages/content/resources/views/filament/block-inspector.blade.php',
            'packages/content/resources/views/filament/sections-page.blade.php',
            'packages/content/resources/views/filament/blueprints-page.blade.php',
            'packages/publication/resources/views/filament/publication-page.blade.php',
            'packages/media/resources/views/filament/media-library-page.blade.php',
            'core/admin-kit/resources/views/filament/media-picker-field.blade.php',
            'core/admin-kit/resources/views/components/approval-banner.blade.php',
            'core/admin-kit/resources/views/components/diff-viewer.blade.php',
            'core/admin-kit/resources/views/components/empty-state.blade.php',
            'core/admin-kit/resources/views/components/saved-view-bar.blade.php',
            'core/admin-kit/resources/views/components/stat-card.blade.php',
            'packages/media/resources/views/filament/media-uses-modal.blade.php',
            'packages/seo/resources/views/overview.blade.php',
            'core/extensions/resources/views/filament/extensions-page.blade.php',
            'core/system/resources/views/filament/doctor-page.blade.php',
            'core/system/resources/views/filament/updates-page.blade.php',
            'core/system/resources/views/filament/recovery-page.blade.php',
        ];

        $tmp = sys_get_temp_dir().'/flexcms-blade-test-'.bin2hex(random_bytes(4));
        mkdir($tmp, 0755, true);

        $app = new Application($root);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        try {
            $fs = new Filesystem;
            $compiler = new BladeCompiler($fs, $tmp);
            $resolver = new EngineResolver;
            $resolver->register('blade', static fn (): CompilerEngine => new CompilerEngine($compiler, $fs));
            $resolver->register('php', static fn (): PhpEngine => new PhpEngine($fs));
            $finder = new FileViewFinder($fs, []);
            $finder->addNamespace('filament-panels', $root.'/vendor/filament/filament/resources/views');
            $finder->addNamespace('filament-widgets', $root.'/vendor/filament/widgets/resources/views');
            $finder->addNamespace('filament', $root.'/vendor/filament/support/resources/views');
            $factory = new Factory($resolver, $finder, new Dispatcher($app));
            $factory->setContainer($app);
            $app->instance('view', $factory);
            $app->instance(\Illuminate\Contracts\View\Factory::class, $factory);
            $app->instance('blade.compiler', $compiler);
            $compiler->anonymousComponentPath($root.'/vendor/filament/filament/resources/views/components', 'filament-panels');
            $compiler->anonymousComponentPath($root.'/vendor/filament/widgets/resources/views/components', 'filament-widgets');
            $compiler->anonymousComponentPath($root.'/vendor/filament/support/resources/views/components', 'filament');

            foreach ($views as $relative) {
                $path = $root.'/'.$relative;
                self::assertFileExists($path, "Missing Blade view: {$relative}");
                $source = (string) file_get_contents($path);
                $compiled = $compiler->compileString($source);
                $compiledFile = $tmp.'/'.md5($relative).'.php';
                file_put_contents($compiledFile, $compiled);

                $output = [];
                $exit = 0;
                exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($compiledFile).' 2>&1', $output, $exit);
                self::assertSame(0, $exit, "Compiled Blade syntax error in {$relative}: ".implode("\n", $output));
            }
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
            Container::setInstance(null);
            $tmpFiles = glob($tmp.'/*');
            foreach ($tmpFiles !== false ? $tmpFiles : [] as $file) {
                unlink($file);
            }
            rmdir($tmp);
        }
    }
}
