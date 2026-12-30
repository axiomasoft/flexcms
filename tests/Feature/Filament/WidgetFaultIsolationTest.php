<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use AzGuard\Filament\Concerns\AuthorizesWidget;
use FlexCMS\Panels\Widgets\SafeWidgetBoundary;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Contracts\View\View;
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

final class WidgetFaultIsolationTest extends TestCase
{
    public function test_widget_exception_renders_degraded_card_and_stops_propagation(): void
    {
        $root = dirname(__DIR__, 3);
        $tmp = sys_get_temp_dir().'/flexcms-widget-test-'.bin2hex(random_bytes(4));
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
            $finder->addNamespace('corex-panels', $root.'/core/panels/resources/views');
            $finder->addNamespace('filament-widgets', $root.'/vendor/filament/widgets/resources/views');
            $factory = new Factory($resolver, $finder, new Dispatcher($app));
            $factory->setContainer($app);
            $app->instance('view', $factory);
            $app->instance(ViewFactoryContract::class, $factory);
            $app->instance('blade.compiler', $compiler);
            $compiler->anonymousComponentPath($root.'/vendor/filament/widgets/resources/views/components', 'filament-widgets');

            $widget = new class extends SafeWidgetBoundary
            {
                use AuthorizesWidget;

                public function render(): View
                {
                    return $this->renderSafe(static fn (): View => throw new \RuntimeException('DB timeout in widget'));
                }
            };

            $stopped = false;
            $widget->exception(new \RuntimeException('Livewire boom'), static function () use (&$stopped): void {
                $stopped = true;
            });

            self::assertTrue($stopped);
            self::assertTrue($widget->degraded);
            $html = $widget->render()->render();
            self::assertStringContainsString('data-widget-degraded="true"', $html);
            self::assertStringContainsString('Widget temporarily unavailable.', $html);
            self::assertStringNotContainsString('DB timeout in widget', $html);
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
            Container::setInstance(null);
            $files = glob($tmp.'/*');
            foreach ($files !== false ? $files : [] as $file) {
                unlink($file);
            }
            rmdir($tmp);
        }
    }
}
