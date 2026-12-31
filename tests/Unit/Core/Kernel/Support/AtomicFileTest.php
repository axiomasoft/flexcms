<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Flex\Kernel\Support\AtomicFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AtomicFileTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms-atomic-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    public function test_write_creates_directories_persists_content_and_respects_mode(): void
    {
        $target = $this->tmpDir.'/nested/dir/data.txt';

        AtomicFile::write($target, 'hello-atomic', fileMode: 0600, dirMode: 0700);

        self::assertFileExists($target);
        self::assertSame('hello-atomic', file_get_contents($target));
        self::assertSame(0600, fileperms($target) & 0777);

        // Overwrite replaces atomically with zero lingering temp files.
        AtomicFile::write($target, 'updated-atomic', fileMode: 0644, dirMode: 0755);
        self::assertSame('updated-atomic', file_get_contents($target));
        self::assertSame(0644, fileperms($target) & 0777);

        $leftovers = glob(dirname($target).'/*.tmp');
        self::assertSame([], $leftovers === false ? [] : $leftovers);
    }

    public function test_write_php_return_and_json_round_trip(): void
    {
        $phpPath = $this->tmpDir.'/manifest.php';
        $payload = ['version' => 2, 'items' => ['a', 'b'], 'active' => true];
        AtomicFile::writePhpReturn($phpPath, $payload);

        self::assertSame($payload, require $phpPath);

        $jsonPath = $this->tmpDir.'/meta.json';
        AtomicFile::writeJson($jsonPath, ['url' => 'https://example.test/a', 'label' => 'Тест'], trailingNewline: true);

        $raw = (string) file_get_contents($jsonPath);
        self::assertStringEndsWith("\n", $raw);
        self::assertStringContainsString('https://example.test/a', $raw);
        self::assertStringContainsString('Тест', $raw);
        self::assertSame(['url' => 'https://example.test/a', 'label' => 'Тест'], json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_write_rejects_symlink_target_and_symlink_directory(): void
    {
        $realFile = $this->tmpDir.'/real.txt';
        file_put_contents($realFile, 'original');
        $symlinkFile = $this->tmpDir.'/link.txt';
        symlink($realFile, $symlinkFile);

        try {
            AtomicFile::write($symlinkFile, 'tampered');
            self::fail('Expected RuntimeException for symlink target.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }
        self::assertSame('original', file_get_contents($realFile));

        $realDir = $this->tmpDir.'/real-dir';
        mkdir($realDir, 0700, true);
        $symlinkDir = $this->tmpDir.'/link-dir';
        symlink($realDir, $symlinkDir);

        try {
            AtomicFile::write($symlinkDir.'/child.txt', 'tampered');
            self::fail('Expected RuntimeException for symlink directory.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }
    }

    public function test_remove_deletes_regular_file_and_ignores_symlinks(): void
    {
        $file = $this->tmpDir.'/remove-me.txt';
        AtomicFile::write($file, 'bye');
        AtomicFile::remove($file);
        self::assertFileDoesNotExist($file);

        $real = $this->tmpDir.'/keep.txt';
        file_put_contents($real, 'keep');
        $link = $this->tmpDir.'/link-keep.txt';
        symlink($real, $link);

        AtomicFile::remove($link);
        self::assertTrue(is_link($link));
        self::assertSame('keep', file_get_contents($real));
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isLink() || ! $item->isDir() ? @unlink($item->getPathname()) : @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
