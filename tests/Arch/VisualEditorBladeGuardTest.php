<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class VisualEditorBladeGuardTest extends TestCase
{
    public function test_no_island_directive_in_blade_templates(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        $scanned = 0;

        foreach (['app', 'core/admin-kit', 'core/panels', 'packages', 'products'] as $dir) {
            $abs = $root.'/'.$dir;
            if (! is_dir($abs)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (str_contains($rel, '/vendor/') || str_contains($rel, '/tests/')) {
                    continue;
                }
                $scanned++;
                $source = (string) file_get_contents($file->getPathname());
                if (self::containsIslandDirective($source)) {
                    $violations[] = $rel;
                }
            }
        }

        self::assertGreaterThan(5, $scanned);
        self::assertSame([], $violations, '@island directive is forbidden in admin/editor Blade templates.');
    }

    public function test_guard_detects_island_directive_and_ignores_comments(): void
    {
        self::assertTrue(self::containsIslandDirective('<div>@island(name: "inspector") ... @endisland</div>'));
        self::assertTrue(self::containsIslandDirective('@island'));
        self::assertFalse(self::containsIslandDirective('{{-- Do not use @island here --}}<div>clean</div>'));
        self::assertFalse(self::containsIslandDirective('<livewire:flexcms-block-inspector :key="\'a\'" />'));
    }

    private static function containsIslandDirective(string $blade): bool
    {
        $stripped = (string) preg_replace('/\{\{--.*?--\}\}|<!--.*?-->/s', '', $blade);

        return preg_match('/@island\b/i', $stripped) === 1;
    }
}
