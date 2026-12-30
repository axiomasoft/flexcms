<?php

declare(strict_types=1);

namespace FlexCMS\Render\Themes;

use DomainException;
use FilesystemIterator;
use FlexCMS\Render\Internal\TemplateGuard;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Static theme and Blade template auditor validating token manifests (`theme.json` + `tokens.json`),
 * Blade compilation purity, `TemplateGuard` rules on block templates, and viewport/escaping checks.
 */
final readonly class ThemeAuditor
{
    public function __construct(
        private BuildTokens $buildTokens = new BuildTokens,
    ) {}

    /**
     * @param  list<string>  $scanRoots  Absolute directories to inspect (e.g. `themes/`, `studio/`)
     * @return array{
     *     ok: bool,
     *     themesChecked: int,
     *     templatesChecked: int,
     *     themes: list<array{name: string, path: string, valid: bool, tokenCount: int, error: ?string}>,
     *     issues: list<array{severity: 'error'|'warning', file: string, code: string, message: string}>,
     * }
     */
    public function audit(array $scanRoots, string $basePath): array
    {
        $themes = [];
        $issues = [];
        $templatesChecked = 0;

        $themeDirs = $this->discoverThemeDirectories($scanRoots);
        $manifestDirs = [];
        $allowedRoots = [$basePath];
        foreach ($themeDirs as $dir) {
            $allowedRoots[] = dirname($dir);
            $allowedRoots[] = $dir;
            if (is_file($dir.'/theme.json') && is_file($dir.'/tokens.json')) {
                $manifestDirs[] = $dir;
            }
        }
        $allowedRoots = array_values(array_unique($allowedRoots));

        /** @var array<string, array{path: string, manifest: array<string, mixed>}> $builtAll */
        $builtAll = [];
        $batchError = null;
        if ($manifestDirs !== []) {
            try {
                $builtAll = $this->buildTokens->handle($manifestDirs, $allowedRoots);
            } catch (Throwable $e) {
                $batchError = $e->getMessage();
            }
        }

        foreach ($themeDirs as $dir) {
            $name = basename($dir);
            $relDir = $this->relativePath($dir, $basePath);
            $hasManifest = is_file($dir.'/theme.json');
            $hasTokens = is_file($dir.'/tokens.json');

            if ($hasManifest && $hasTokens) {
                $matched = null;
                foreach ($builtAll as $entry) {
                    if (dirname($entry['path']) === $dir || basename(dirname($entry['path'])) === $name) {
                        $matched = $entry;
                        break;
                    }
                }
                if ($matched !== null) {
                    $tokens = is_array($matched['manifest']['tokens'] ?? null)
                        ? $matched['manifest']['tokens']
                        : [];
                    $themes[] = [
                        'name' => $name,
                        'path' => $relDir,
                        'valid' => true,
                        'tokenCount' => count($tokens),
                        'error' => null,
                    ];
                } else {
                    $errMessage = $batchError ?? 'Invalid theme manifest or token palette.';
                    try {
                        $this->buildTokens->handle([$dir], $allowedRoots);
                    } catch (Throwable $e) {
                        $errMessage = $e->getMessage();
                    }
                    $themes[] = [
                        'name' => $name,
                        'path' => $relDir,
                        'valid' => false,
                        'tokenCount' => 0,
                        'error' => $errMessage,
                    ];
                    $issues[] = [
                        'severity' => 'error',
                        'file' => $relDir.'/theme.json',
                        'code' => 'invalid_theme_tokens',
                        'message' => $errMessage,
                    ];
                }
            } elseif ($hasManifest || $hasTokens) {
                $themes[] = [
                    'name' => $name,
                    'path' => $relDir,
                    'valid' => false,
                    'tokenCount' => 0,
                    'error' => 'Theme must provide both theme.json and tokens.json.',
                ];
                $issues[] = [
                    'severity' => 'warning',
                    'file' => $relDir,
                    'code' => 'incomplete_theme_manifest',
                    'message' => 'Theme directory has only one of theme.json or tokens.json.',
                ];
            } else {
                $themes[] = [
                    'name' => $name,
                    'path' => $relDir,
                    'valid' => true,
                    'tokenCount' => 0,
                    'error' => null,
                ];
            }
        }

        $tempDir = sys_get_temp_dir().'/flexcms-theme-audit-'.bin2hex(random_bytes(6));
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0700, true);
        }

        try {
            $compiler = new BladeCompiler(new Filesystem, $tempDir);

            foreach ($this->discoverBladeFiles($scanRoots) as $filePath) {
                $templatesChecked++;
                $relPath = $this->relativePath($filePath, $basePath);
                $source = file_get_contents($filePath);
                if (! is_string($source)) {
                    $issues[] = [
                        'severity' => 'error',
                        'file' => $relPath,
                        'code' => 'unreadable_template',
                        'message' => 'Unable to read Blade template file.',
                    ];

                    continue;
                }

                try {
                    $compiled = $compiler->compileString($source);
                    if (trim($compiled) === '' && trim($source) !== '') {
                        $issues[] = [
                            'severity' => 'warning',
                            'file' => $relPath,
                            'code' => 'empty_compiled_output',
                            'message' => 'Template compiled to empty output.',
                        ];
                    }
                } catch (Throwable $e) {
                    $issues[] = [
                        'severity' => 'error',
                        'file' => $relPath,
                        'code' => 'blade_compile_error',
                        'message' => $e->getMessage(),
                    ];
                }

                if ($this->isBlockTemplate($relPath)) {
                    try {
                        TemplateGuard::assertSafeTemplate($source, $relPath);
                    } catch (DomainException $e) {
                        $issues[] = [
                            'severity' => 'error',
                            'file' => $relPath,
                            'code' => 'template_guard_violation',
                            'message' => $e->getMessage(),
                        ];
                    }
                }

                $stripped = TemplateGuard::stripBladeComments($source);
                if (preg_match('/\{!!\s*.+?\s*!!\}/s', $stripped) === 1) {
                    $issues[] = [
                        'severity' => 'warning',
                        'file' => $relPath,
                        'code' => 'raw_unescaped_output',
                        'message' => 'Template contains unescaped {!! ... !!} output; verify sanitization or move to trusted layout allowlist.',
                    ];
                }

                if (
                    preg_match('/<html\b|<!doctype\s+html/i', $stripped) === 1
                    && preg_match('/<meta\s+[^>]*name\s*=\s*["\']viewport["\']/i', $stripped) !== 1
                ) {
                    $issues[] = [
                        'severity' => 'warning',
                        'file' => $relPath,
                        'code' => 'missing_viewport_meta',
                        'message' => 'Full HTML document is missing <meta name="viewport">.',
                    ];
                }
            }
        } finally {
            $this->cleanupDir($tempDir);
        }

        $hasErrors = false;
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'error') {
                $hasErrors = true;
                break;
            }
        }

        return [
            'ok' => ! $hasErrors,
            'themesChecked' => count($themes),
            'templatesChecked' => $templatesChecked,
            'themes' => $themes,
            'issues' => $issues,
        ];
    }

    /**
     * @param  list<string>  $scanRoots
     * @return list<string>
     */
    private function discoverThemeDirectories(array $scanRoots): array
    {
        $dirs = [];
        foreach ($scanRoots as $root) {
            if (! is_dir($root)) {
                continue;
            }
            if (is_file($root.'/theme.json') || is_file($root.'/tokens.json')) {
                $dirs[] = $root;

                continue;
            }
            $children = glob(rtrim($root, '/').'/*', GLOB_ONLYDIR);
            if ($children === false) {
                continue;
            }
            foreach ($children as $child) {
                if (
                    is_file($child.'/theme.json')
                    || is_file($child.'/tokens.json')
                    || is_dir($child.'/layouts')
                    || is_dir($child.'/blocks')
                ) {
                    $dirs[] = $child;
                }
            }
        }
        $dirs = array_values(array_unique($dirs));
        sort($dirs, SORT_STRING);

        return $dirs;
    }

    /**
     * @param  list<string>  $scanRoots
     * @return list<string>
     */
    private function discoverBladeFiles(array $scanRoots): array
    {
        $files = [];
        foreach ($scanRoots as $root) {
            if (! is_dir($root)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);

        return $files;
    }

    private function isBlockTemplate(string $relPath): bool
    {
        return preg_match('#(?:^|/)blocks/[^/]+/(?:views/)?[^/]+\.blade\.php$#', $relPath) === 1;
    }

    private function relativePath(string $path, string $basePath): string
    {
        $prefix = rtrim($basePath, '/').'/';
        if (str_starts_with($path, $prefix)) {
            return substr($path, strlen($prefix));
        }

        return $path;
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }
}
