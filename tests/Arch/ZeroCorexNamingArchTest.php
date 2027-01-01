<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class ZeroCorexNamingArchTest extends TestCase
{
    /** @var list<string> */
    private const array SCAN_PATHS = [
        'core',
        'packages',
        'app',
        'config',
        'editions',
        'examples',
        'docs',
        'tests',
        'tools',
        'composer.json',
        'composer.lock',
    ];

    /**
     * Explicit negative-guard files that forbid legacy `corex/` or `extra/corex`.
     *
     * @var list<string>
     */
    private const array NEGATIVE_GUARD_FILES = [
        'tests/Arch/ZeroCorexNamingArchTest.php',
        'tests/Arch/VendorReadOnlyArchTest.php',
        'tests/Arch/ZeroLegacyDirectoriesTest.php',
        'tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php',
        'tools/release/EditionDistBuilder.php',
        'tools/release/build-platform-dist.php',
        'tools/release/verify-platform-dist.php',
    ];

    public function test_no_legacy_corex_filenames_or_content_remain(): void
    {
        $root = dirname(__DIR__, 2);
        $guards = array_fill_keys(self::NEGATIVE_GUARD_FILES, true);
        $violations = [];

        foreach (self::SCAN_PATHS as $entry) {
            $full = $root.'/'.$entry;
            if (is_file($full)) {
                $this->scanFile($root, $full, $guards, $violations);

                continue;
            }
            if (! is_dir($full)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (str_contains($rel, '/vendor/') || str_contains($rel, '/node_modules/') || isset($guards[$rel])) {
                    continue;
                }
                if (stripos($rel, 'corex') !== false) {
                    $violations[] = "filename: {$rel}";
                }
                $this->scanFile($root, $file->getPathname(), $guards, $violations);
            }
        }

        self::assertSame([], $violations, "Legacy 'corex' references found:\n".implode("\n", $violations));
    }

    /**
     * @param  array<string, true>  $guards
     * @param  list<string>  $violations
     */
    private function scanFile(string $root, string $path, array $guards, array &$violations): void
    {
        $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
        if (isset($guards[$rel])) {
            return;
        }

        $content = file_get_contents($path);
        if (! is_string($content)) {
            return;
        }

        if (preg_match('/corex/i', $content) === 1) {
            $lines = preg_split('/\R/', $content);
            if ($lines === false) {
                return;
            }
            foreach ($lines as $idx => $line) {
                if (preg_match('/corex/i', $line) === 1) {
                    $violations[] = sprintf('%s:%d: %s', $rel, $idx + 1, substr(trim($line), 0, 120));
                    if (count($violations) >= 50) {
                        return;
                    }
                }
            }
        }
    }
}
