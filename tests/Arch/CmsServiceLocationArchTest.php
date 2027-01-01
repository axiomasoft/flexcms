<?php

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Container\Container;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class CmsServiceLocationArchTest extends TestCase
{
    public function test_cms_services_receive_dependencies_without_global_container_lookups(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $packages = glob($root.'/packages/*/src', GLOB_ONLYDIR);
        self::assertIsArray($packages);
        self::assertNotEmpty($packages);
        $violations = [];

        foreach ($packages as $package) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package));
            foreach ($files as $file) {
                if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = substr($file->getPathname(), strlen($root) + 1);
                // Filament creates components itself. Slot handlers remain under the same rule as services.
                if (str_contains($path, '/src/Filament/') || $path === 'packages/seo/src/Admin/SeoOverviewPage.php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                foreach ($this->locations($parser, $finder, $source) as $line) {
                    $violations[] = $path.':'.$line;
                }
            }
        }

        self::assertSame([], $violations, 'Inject CMS service dependencies through constructors or operation arguments.');
    }

    public function test_guard_recognizes_aliases_and_ignores_ordinary_service_methods(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Example;
            use Illuminate\Container\Container as Services;
            use function app as services;
            $service->resolve();
            $app->make(Service::class);
            services(Service::class);
            \resolve(Service::class);
            Services::getInstance();
            PHP;

        self::assertSame([7, 8, 9], $this->locations((new ParserFactory)->createForNewestSupportedVersion(), new NodeFinder, $source));
    }

    /** @return list<int> */
    private function locations(Parser $parser, NodeFinder $finder, string $source): array
    {
        $nodes = (new NodeTraverser(new NameResolver))->traverse($parser->parse($source) ?? []);
        $calls = $finder->find($nodes, static function (Node $node): bool {
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                return in_array(strtolower($node->name->toString()), ['app', 'resolve'], true);
            }

            return $node instanceof Node\Expr\StaticCall
                && $node->class instanceof Node\Name
                && $node->name instanceof Node\Identifier
                && strcasecmp($node->class->toString(), Container::class) === 0
                && strcasecmp($node->name->toString(), 'getInstance') === 0;
        });

        return array_values(array_map(static fn (Node $call): int => $call->getStartLine(), $calls));
    }
}
