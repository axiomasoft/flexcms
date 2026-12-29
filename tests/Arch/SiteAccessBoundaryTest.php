<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class SiteAccessBoundaryTest extends TestCase
{
    /** Resolve imported aliases and inspect both class references and string service keys. */
    private function check(string $source): void
    {
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        if ($ast === null) {
            return;
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        foreach ((new NodeFinder)->find($nodes, static fn (Node $node): bool => $node instanceof Node\Name
            || $node instanceof Node\Scalar\String_ || $node instanceof Node\Identifier) as $node) {
            $name = match (true) {
                $node instanceof Node\Scalar\String_ => $node->value,
                $node instanceof Node\Name, $node instanceof Node\Identifier => $node->toString(),
                default => '',
            };
            $target = strtolower(str_replace(['.', '-', '_'], '', basename(str_replace('\\', '/', $name))));
            if (in_array($target, ['datascopeauthorizer', 'fieldusepolicy', 'fieldusesnapshot', 'scopedfieldpolicy'], true)) {
                throw new \LogicException('sites.direct_field_access');
            }
        }
    }

    public function test_only_scoped_field_adapter_resolves_core_contracts(): void
    {
        $root = dirname(__DIR__, 2);
        $checked = [];
        foreach (['app', 'packages'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory)) as $file) {
                if (! $file instanceof \SplFileInfo) {
                    continue;
                }
                $pathname = $file->getPathname();
                if ($file->getExtension() !== 'php' || $pathname === $root.'/app/Compat/LegacySites/Fields/SiteFieldPolicy.php') {
                    continue;
                }
                $source = file_get_contents($pathname);
                self::assertIsString($source);
                $this->check($source);
                $checked[] = $pathname;
            }
        }
        self::assertContains($root.'/packages/content/src/Filament/PageResource.php', $checked);
        self::assertContains($root.'/app/Providers/Filament/AdminPanelProvider.php', $checked);
        self::assertContains($root.'/packages/site/src/SiteModule.php', $checked);
    }

    public function test_rejects_resource_import_resolution_and_facade_without_changing_sources(): void
    {
        $sources = [
            'use CoreX\Data\Contracts\DataScopeAuthorizer as Bypass; class Resource { public function __construct(Bypass $service) {} }',
            'class Resource { public function read() { return app("CoreX\\\\Data\\\\Contracts\\\\FieldUsePolicy"); } }',
            'class Resource { public function list() { return \Facades\CoreX\Data\Contracts\FieldUsePolicy::plan(); } }',
            'class Resource { public function edit() { return app()->make(\CoreX\Data\Contracts\DataScopeAuthorizer::class); } }',
        ];
        foreach ($sources as $source) {
            $file = tempnam(sys_get_temp_dir(), 'resource-');
            self::assertIsString($file);
            file_put_contents($file, '<?php '.$source);
            $before = hash_file('sha256', $file);
            try {
                $content = file_get_contents($file);
                self::assertIsString($content);
                $this->check($content);
                self::fail('Field bypass was accepted');
            } catch (\LogicException $exception) {
                self::assertSame('sites.direct_field_access', $exception->getMessage());
                self::assertSame($before, hash_file('sha256', $file));
            } finally {
                unlink($file);
            }
        }
    }
}
