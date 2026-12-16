<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\{Node, NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\NodeVisitor\NameResolver;
use PHPUnit\Framework\TestCase;

final class SiteAccessBoundaryTest extends TestCase
{
    /** Resolve imported aliases and inspect both class references and string service keys. */
    private function check(string $source): void
    {
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        foreach ((new NodeFinder)->find($nodes, fn ($node) => $node instanceof Node\Name
            || $node instanceof Node\Scalar\String_ || $node instanceof Node\Identifier) as $node) {
            $name = $node instanceof Node\Scalar\String_ ? $node->value : $node->toString();
            $target = strtolower(str_replace(['.', '-', '_'], '', basename(str_replace('\\', '/', $name))));
            if (in_array($target, ['datascopeauthorizer', 'fieldusepolicy', 'fieldusesnapshot', 'scopedfieldpolicy'], true)) {
                throw new \LogicException('sites.direct_field_access');
            }
        }
    }

    public function testOnlyScopedFieldAdapterResolvesCoreContracts(): void
    {
        $root = dirname(__DIR__, 2);
        $checked = [];
        foreach (['app', 'packages'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory)) as $file) {
                if ($file->getExtension() !== 'php' || $file->getPathname() === $root.'/packages/sites/src/Fields/SiteFieldPolicy.php') {
                    continue;
                }
                $this->check(file_get_contents($file->getPathname()));
                $checked[] = $file->getPathname();
            }
        }
        self::assertContains($root.'/app/Bridge/Admin/EditNode.php', $checked);
        self::assertContains($root.'/packages/sites/src/Authorize.php', $checked);
    }

    public function testRejectsResourceImportResolutionAndFacadeWithoutChangingSources(): void
    {
        $sources = [
            'use CoreX\Data\Contracts\DataScopeAuthorizer as Bypass; class Resource { public function __construct(Bypass $service) {} }',
            'class Resource { public function read() { return app("CoreX\\\\Data\\\\Contracts\\\\FieldUsePolicy"); } }',
            'class Resource { public function list() { return \Facades\CoreX\Data\Contracts\FieldUsePolicy::plan(); } }',
            'class Resource { public function edit() { return app()->make(\CoreX\Data\Contracts\DataScopeAuthorizer::class); } }',
        ];
        foreach ($sources as $source) {
            $file = tempnam(sys_get_temp_dir(), 'resource-');
            file_put_contents($file, '<?php '.$source);
            $before = hash_file('sha256', $file);
            try {
                $this->check(file_get_contents($file));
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
