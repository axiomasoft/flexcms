<?php

declare(strict_types=1);

namespace Tests\Arch;

use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\Widget;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class AzGuardSurfaceTraitArchTest extends TestCase
{
    /** @var list<string> */
    private const array PACKMAN_TRAITS = [
        'Packman\\Filament\\Concerns\\Authorization\\AuthorizesPage',
        'Packman\\Filament\\Concerns\\Authorization\\AuthorizesResource',
        'Packman\\Filament\\Concerns\\Authorization\\AuthorizesWidget',
        'Packman\\Filament\\Concerns\\Authorization\\AuthorizesRelationManager',
    ];

    /** @var array<string, string> */
    private const array BASE_CLASS_REQUIRED_TRAIT = [
        Page::class => 'AzGuard\\Filament\\Concerns\\AuthorizesPage',
        \Filament\Resources\Resource::class => 'AzGuard\\Filament\\Concerns\\AuthorizesResource',
        Widget::class => 'AzGuard\\Filament\\Concerns\\AuthorizesWidget',
        StatsOverviewWidget::class => 'AzGuard\\Filament\\Concerns\\AuthorizesWidget',
        RelationManager::class => 'AzGuard\\Filament\\Concerns\\AuthorizesRelationManager',
    ];

    /** @var list<string> */
    private const array EDITABLE_COLUMNS = [
        TextInputColumn::class,
        ToggleColumn::class,
        SelectColumn::class,
        CheckboxColumn::class,
    ];

    public function test_all_filament_surfaces_use_azguard_traits_and_no_inline_editable_columns(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $checked = 0;

        foreach (['app', 'core/admin-kit/src', 'core/panels/src', 'packages', 'products'] as $dir) {
            $abs = $root.'/'.$dir;
            if (! is_dir($abs)) {
                continue;
            }
            foreach (self::phpFiles($abs) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                if (str_contains($rel, '/tests/') || str_contains($rel, '/Fixtures/')) {
                    continue;
                }
                $source = (string) file_get_contents($file);
                $checked++;
                array_push($violations, ...self::inspectSource($parser, $finder, $source, $rel));
            }
        }

        self::assertGreaterThan(10, $checked);
        self::assertSame([], array_values(array_unique($violations)), 'All Filament surfaces must use AzGuard\\Filament\\Concerns\\Authorizes* traits.');
    }

    public function test_rejects_direct_packman_trait_and_missing_azguard_trait_and_inline_column(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $directPackman = <<<'PHP'
<?php
namespace Demo;
use Filament\Pages\Page;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
final class BadPage extends Page {
    use AuthorizesPage;
}
PHP;
        self::assertNotEmpty(self::inspectSource($parser, $finder, $directPackman, 'BadPage.php'));

        $missingTrait = <<<'PHP'
<?php
namespace Demo;
use Filament\Pages\Page;
final class OpenPage extends Page {}
PHP;
        self::assertNotEmpty(self::inspectSource($parser, $finder, $missingTrait, 'OpenPage.php'));

        $inlineEditable = <<<'PHP'
<?php
namespace Demo;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
final class InlineResource extends Resource {
    use AuthorizesResource;
    public static function table(Table $table): Table {
        return $table->columns([ToggleColumn::make('is_active')]);
    }
}
PHP;
        self::assertNotEmpty(self::inspectSource($parser, $finder, $inlineEditable, 'InlineResource.php'));

        $safeResource = <<<'PHP'
<?php
namespace Demo;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;
final class SafeResource extends Resource {
    use AuthorizesResource;
    public static function table(Table $table): Table {
        return $table->columns([IconColumn::make('is_active')->boolean()]);
    }
}
PHP;
        self::assertSame([], self::inspectSource($parser, $finder, $safeResource, 'SafeResource.php'));
    }

    /** @return list<string> */
    private static function inspectSource(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $classNode) {
            if ($classNode->isAnonymous() || $classNode->extends === null) {
                continue;
            }
            $parent = $classNode->extends->toString();
            $usedTraits = [];
            foreach ($classNode->getTraitUses() as $traitUse) {
                foreach ($traitUse->traits as $trait) {
                    $usedTraits[] = $trait->toString();
                }
            }

            foreach ($usedTraits as $trait) {
                if (in_array($trait, self::PACKMAN_TRAITS, true)) {
                    $violations[] = "{$label}:{$classNode->getStartLine()} uses direct Packman trait {$trait}";
                }
            }

            if (isset(self::BASE_CLASS_REQUIRED_TRAIT[$parent])) {
                $required = self::BASE_CLASS_REQUIRED_TRAIT[$parent];
                if (! in_array($required, $usedTraits, true)) {
                    $violations[] = "{$label}:{$classNode->getStartLine()} extends {$parent} without {$required}";
                }
            }

            if ($parent === \Filament\Resources\Resource::class) {
                foreach ($finder->findInstanceOf($classNode, Node\Expr\StaticCall::class) as $call) {
                    if (! $call->class instanceof Node\Name) {
                        continue;
                    }
                    $callee = $call->class->toString();
                    if (in_array($callee, self::EDITABLE_COLUMNS, true)) {
                        $violations[] = "{$label}:{$call->getStartLine()} uses inline editable column {$callee}";
                    }
                }
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
