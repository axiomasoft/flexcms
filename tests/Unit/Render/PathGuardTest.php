<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use DomainException;
use FlexCMS\Render\Internal\PathGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PathGuard::class)]
final class PathGuardTest extends TestCase
{
    private string $tmpDir = '';

    private string $outsideDir = '';

    protected function setUp(): void
    {
        $base = sys_get_temp_dir().'/flexcms_pathguard_'.bin2hex(random_bytes(6));
        $this->tmpDir = $base.'/root';
        $this->outsideDir = $base.'/outside';
        mkdir($this->tmpDir.'/views', 0700, true);
        mkdir($this->outsideDir, 0700, true);
        file_put_contents($this->tmpDir.'/views/Hero.blade.php', '<h1>Hero</h1>');
        file_put_contents($this->outsideDir.'/secret.txt', 'secret');
        PathGuard::resetDirectoryScanCount();
    }

    protected function tearDown(): void
    {
        $this->removeDir(dirname($this->tmpDir));
    }

    public function test_assert_safe_relative_path_accepts_clean_and_rejects_traversal_patterns(): void
    {
        self::assertSame('views/Hero.blade.php', PathGuard::assertSafeRelativePath('views/Hero.blade.php'));

        foreach ([
            '',
            '/etc/passwd',
            "views/a\0b.php",
            'views\\Hero.blade.php',
            'phar:///tmp/evil.phar',
            '../secret.txt',
            'views/../Hero.blade.php',
            './views/Hero.blade.php',
            'views//Hero.blade.php',
        ] as $bad) {
            try {
                PathGuard::assertSafeRelativePath($bad);
                self::fail("Expected DomainException for unsafe path '{$bad}'.");
            } catch (DomainException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_resolves_trusted_and_root_contained_files_with_exact_case_and_no_symlinks(): void
    {
        $expected = realpath($this->tmpDir.'/views/Hero.blade.php');
        self::assertSame($expected, PathGuard::resolveTrustedRelativeFile($this->tmpDir, 'views/Hero.blade.php'));
        self::assertSame(0, PathGuard::directoryScanCount());

        self::assertSame($expected, PathGuard::resolveWithinRoot($this->tmpDir, 'views/Hero.blade.php', [dirname($this->tmpDir)]));
        self::assertGreaterThan(0, PathGuard::directoryScanCount());

        // Case mismatch must be rejected
        $this->assertThrowsPrefix(
            'case_mismatch:',
            fn (): string => PathGuard::resolveWithinRoot($this->tmpDir, 'views/hero.blade.php', [dirname($this->tmpDir)]),
        );

        // Outside allowed roots must be rejected
        $this->assertThrowsPrefix(
            'outside_allowed_roots:',
            fn (): string => PathGuard::assertAllowedRoot($this->tmpDir, [$this->outsideDir]),
        );

        // Symlink inside root must be rejected
        symlink($this->outsideDir.'/secret.txt', $this->tmpDir.'/views/link.blade.php');
        $this->assertThrowsPrefix(
            'symlink_forbidden:',
            fn (): string => PathGuard::resolveTrustedRelativeFile($this->tmpDir, 'views/link.blade.php'),
        );
        $this->assertThrowsPrefix(
            'symlink_forbidden:',
            fn (): string => PathGuard::resolveWithinRoot($this->tmpDir, 'views/link.blade.php', [dirname($this->tmpDir)]),
        );
    }

    public function test_scan_files_returns_sorted_relative_paths_and_rejects_symlinks_and_case_collisions(): void
    {
        file_put_contents($this->tmpDir.'/views/Alpha.blade.php', 'a');
        $files = PathGuard::scanFiles($this->tmpDir.'/views', $this->tmpDir, [dirname($this->tmpDir)]);
        self::assertSame(['Alpha.blade.php', 'Hero.blade.php'], $files);

        file_put_contents($this->tmpDir.'/views/hero.blade.php', 'collision');
        $this->assertThrowsPrefix(
            'case_collision:',
            fn (): array => PathGuard::scanFiles($this->tmpDir.'/views', $this->tmpDir, [dirname($this->tmpDir)]),
        );
        unlink($this->tmpDir.'/views/hero.blade.php');

        symlink($this->outsideDir.'/secret.txt', $this->tmpDir.'/views/evil.php');
        $this->assertThrowsPrefix(
            'symlink_forbidden:',
            fn (): array => PathGuard::scanFiles($this->tmpDir.'/views', $this->tmpDir, [dirname($this->tmpDir)]),
        );
    }

    /**
     * @param  non-empty-string  $prefix
     * @param  callable(): mixed  $fn
     */
    private function assertThrowsPrefix(string $prefix, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected DomainException starting with '{$prefix}'.");
        } catch (DomainException $e) {
            self::assertStringStartsWith($prefix, $e->getMessage());
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $entries = @scandir($dir);
        if (! is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }
}
