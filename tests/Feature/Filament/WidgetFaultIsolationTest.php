<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\SiteOverviewWidget;
use AzGuard\Filament\Concerns\AuthorizesWidget;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Panels\Widgets\SafeWidgetBoundary;
use Flex\Publication\Contracts\ReleaseRepository;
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
use Tenant\Enums\IsolationMode;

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
            $finder->addNamespace('flex-panels', $root.'/core/panels/resources/views');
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

    public function test_site_overview_widget_renders_degraded_card_on_database_error(): void
    {
        $root = dirname(__DIR__, 3);
        $tmp = sys_get_temp_dir().'/flexcms-overview-widget-'.bin2hex(random_bytes(4));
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
            $finder->addNamespace('flex-panels', $root.'/core/panels/resources/views');
            $finder->addNamespace('filament-widgets', $root.'/vendor/filament/widgets/resources/views');
            $factory = new Factory($resolver, $finder, new Dispatcher($app));
            $factory->setContainer($app);
            $app->instance('view', $factory);
            $app->instance(ViewFactoryContract::class, $factory);
            $app->instance('blade.compiler', $compiler);
            $compiler->anonymousComponentPath($root.'/vendor/filament/widgets/resources/views/components', 'filament-widgets');

            $tenantId = '01950000-0000-7000-8000-000000000010';
            $app->instance(ExecutionContext::class, new ExecutionContext(
                installationId: '01950000-0000-7000-8000-000000000001',
                tenantId: $tenantId,
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension($tenantId, 'site', '01950000-0000-7000-8000-000000000100'),
                locale: 'ru',
                channel: 'web',
                restoreEpoch: str_repeat('a', 64),
                appId: '01950000-0000-7000-8000-000000000002',
            ));

            $releases = self::createStub(ReleaseRepository::class);
            $releases->method('head')->willThrowException(new \RuntimeException('DB connection lost'));
            $app->instance(ReleaseRepository::class, $releases);

            $documents = self::createStub(DocumentRepository::class);
            $documents->method('latestPageRevisions')->willThrowException(new \RuntimeException('DB connection lost'));
            $app->instance(DocumentRepository::class, $documents);

            $widget = new SiteOverviewWidget;
            $view = $widget->render();

            self::assertTrue($widget->degraded, 'Expected SafeWidgetBoundary to catch DB failure instead of showing 0 pages.');
            $html = $view->render();
            self::assertStringContainsString('data-widget-degraded="true"', $html);
            self::assertStringContainsString('Widget temporarily unavailable.', $html);
            self::assertStringNotContainsString('DB connection lost', $html);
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
