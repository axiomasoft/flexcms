<?php

declare(strict_types=1);

namespace Tests\Feature\Templates;

use FlexCMS\Render\Internal\TemplateGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use PHPUnit\Framework\TestCase;

final class BladeTemplateIntegrityTest extends TestCase
{
    public function test_site_layout_renders_cleanly_with_escaping_a11y_and_token_sanitization(): void
    {
        $root = dirname(__DIR__, 3);
        $tmp = sys_get_temp_dir().'/flexcms-tpl-test-'.bin2hex(random_bytes(4));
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
            $finder = new FileViewFinder($fs, [$root.'/packages/publication/resources/views']);
            $factory = new Factory($resolver, $finder, new Dispatcher($app));
            $factory->setContainer($app);
            $translator = new Translator(new ArrayLoader, 'ru');

            $app->instance('view', $factory);
            $app->instance(ViewFactoryContract::class, $factory);
            $app->instance('translator', $translator);

            $html = $factory->file($root.'/packages/publication/resources/views/layouts/site.blade.php', [
                'locale' => 'ru',
                'title' => 'Test <script>alert(1)</script>',
                'description' => 'Safe description',
                'canonical' => 'https://example.invalid/home',
                'siteName' => 'FlexCMS <b>Demo</b>',
                'siteId' => 'site-1',
                'navigation' => [
                    ['href' => '/', 'label' => 'Главная', 'current' => true],
                    ['href' => '/about', 'label' => '<img src=x onerror=alert(1)>', 'current' => false],
                ],
                'tokens' => [
                    '--site-paper' => '#ffffff',
                    '--evil;color:red' => '#000000',
                    '--injected' => 'red;}body{display:none',
                ],
                'content' => '<section><h1>Hello</h1></section>',
            ])->render();

            self::assertStringContainsString('<!doctype html>', $html);
            self::assertStringContainsString('<html lang="ru">', $html);
            self::assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
            self::assertStringContainsString('class="skip-to-content"', $html);
            self::assertStringContainsString('<main id="main" data-site="site-1">', $html);
            self::assertStringContainsString('aria-current="page"', $html);
            self::assertStringContainsString('--site-paper:#ffffff;', $html);
            self::assertStringNotContainsString('<script>alert(1)</script>', $html);
            self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
            self::assertStringNotContainsString('--evil', $html);
            self::assertStringNotContainsString('body{display:none', $html);
            self::assertStringContainsString('<section><h1>Hello</h1></section>', $html);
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

    public function test_all_public_block_templates_pass_template_guard(): void
    {
        $root = dirname(__DIR__, 3);
        $patterns = [
            $root.'/packages/*/blocks/*/views/*.blade.php',
            $root.'/themes/*/blocks/*/*.blade.php',
            $root.'/projects/*/blocks/*/*.blade.php',
        ];
        $templates = [];
        foreach ($patterns as $pattern) {
            $found = glob($pattern);
            if ($found !== false) {
                $templates = [...$templates, ...$found];
            }
        }
        sort($templates, SORT_STRING);
        self::assertGreaterThanOrEqual(14, count($templates));

        foreach ($templates as $path) {
            $source = (string) file_get_contents($path);
            $rel = substr($path, strlen($root) + 1);
            TemplateGuard::assertSafeTemplate($source, $rel);
        }
        self::addToAssertionCount(count($templates));
    }

    public function test_en_and_ru_translation_catalogs_have_identical_keys(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['admin', 'public'] as $group) {
            $en = require $root."/lang/en/{$group}.php";
            $ru = require $root."/lang/ru/{$group}.php";
            self::assertIsArray($en);
            self::assertIsArray($ru);
            $enKeys = array_keys($en);
            $ruKeys = array_keys($ru);
            sort($enKeys, SORT_STRING);
            sort($ruKeys, SORT_STRING);
            self::assertSame($enKeys, $ruKeys, "Locale key mismatch in lang/*/{$group}.php");
        }
    }
}
