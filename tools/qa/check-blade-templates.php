<?php

declare(strict_types=1);

/**
 * Blade Template QA Validator:
 * 1. Discovers all .blade.php files in app/, packages/, themes/, studio/ (skipping vendor/).
 * 2. Compiles every template with Illuminate\View\Compilers\BladeCompiler and runs `php -l`.
 * 3. Scans for unsafe single-quoted JS interpolation in wire:/x-/on* attributes ('{{ ... }}').
 * 4. Reports unescaped {!! ... !!} output outside the explicit reviewed allowlist.
 * 5. Flags full HTML documents (<!doctype / <html) missing <meta name="viewport".
 * 6. Runs FlexCMS\Render\Internal\TemplateGuard::assertSafeTemplate() on every public block template.
 *
 * Usage:
 *   php tools/qa/check-blade-templates.php [--report-only] [--json]
 */
$repoRoot = dirname(__DIR__, 2);
$rawArgv = $_SERVER['argv'] ?? null;
$args = is_array($rawArgv) ? array_values(array_filter(array_slice($rawArgv, 1), 'is_string')) : [];
$reportOnly = in_array('--report-only', $args, true);
$jsonOutput = in_array('--json', $args, true);

$autoloadCandidates = array_filter([
    $repoRoot.'/vendor/autoload.php',
    getcwd() !== false ? getcwd().'/vendor/autoload.php' : null,
]);

$loaded = false;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $loaded = true;
        break;
    }
}

if (! $loaded) {
    fwrite(STDERR, "Unable to locate vendor/autoload.php\n");
    exit(2);
}

use FlexCMS\Render\Internal\TemplateGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

/**
 * Explicitly reviewed unescaped output ({!! ... !!}) allowlist.
 * Key format: relative path => list of exact trimmed snippets allowed.
 *
 * @var array<string, list<string>>
 */
const REVIEWED_RAW_OUTPUT_ALLOWLIST = [
    // Trusted server-rendered Livewire editor shell fragment.
    'packages/content/resources/views/filament/editor-shell.blade.php' => ['{!! $editor !!}'],
    // Trusted pre-rendered public block HTML compiled through TemplateGuard + JSON-LD escaped with JSON_HEX_*.
    'packages/publication/resources/views/layouts/site.blade.php' => ["{!! \$content ?? '' !!}", '{!! $jsonLd !!}'],
];

/** @var list<string> */
$scanDirs = ['app', 'core/extensions', 'core/panels', 'core/system', 'packages', 'products', 'themes', 'studio'];

/** @var list<string> */
$templates = [];
foreach ($scanDirs as $dir) {
    $abs = $repoRoot.'/'.$dir;
    if (! is_dir($abs)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $file): bool {
                if ($file->isDir() && $file->getFilename() === 'vendor') {
                    return false;
                }

                return true;
            },
        ),
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
            $templates[] = $file->getPathname();
        }
    }
}
sort($templates, SORT_STRING);

$isPublicBlockTemplate = static function (string $relPath): bool {
    return preg_match('#^core/[^/]+/blocks/[^/]+/views/[^/]+\.blade\.php$#', $relPath) === 1
        || preg_match('#^packages/[^/]+/blocks/[^/]+/views/[^/]+\.blade\.php$#', $relPath) === 1
        || preg_match('#^products/(?:[^/]+/)*blocks/[^/]+/views/[^/]+\.blade\.php$#', $relPath) === 1
        || preg_match('#^themes/[^/]+/blocks/[^/]+/[^/]+\.blade\.php$#', $relPath) === 1
        || preg_match('#^studio/[^/]+/blocks/[^/]+/[^/]+\.blade\.php$#', $relPath) === 1;
};

$lineNumberAt = static fn (string $text, int $offset): int => substr_count(substr($text, 0, $offset), "\n") + 1;

$tempDir = sys_get_temp_dir().'/flexcms-blade-qa-'.bin2hex(random_bytes(6));
if (! mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
    fwrite(STDERR, "Failed to create temp dir: {$tempDir}\n");
    exit(2);
}

$removeDir = static function (string $dir): void {
    if (! is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
};

$app = new Application($repoRoot);
Container::setInstance($app);
Facade::clearResolvedInstances();
Facade::setFacadeApplication($app);

$filesystem = new Filesystem;
$compiler = new BladeCompiler($filesystem, $tempDir);
$resolver = new EngineResolver;
$resolver->register('blade', static fn (): CompilerEngine => new CompilerEngine($compiler, $filesystem));
$resolver->register('php', static fn (): PhpEngine => new PhpEngine($filesystem));
$finder = new FileViewFinder($filesystem, []);
$finder->addNamespace('filament-panels', $repoRoot.'/vendor/filament/filament/resources/views');
$finder->addNamespace('filament-widgets', $repoRoot.'/vendor/filament/widgets/resources/views');
$finder->addNamespace('filament', $repoRoot.'/vendor/filament/support/resources/views');
$viewFactory = new Factory($resolver, $finder, new Dispatcher($app));
$viewFactory->setContainer($app);
$app->instance('view', $viewFactory);
$app->instance(ViewFactoryContract::class, $viewFactory);
$app->instance('blade.compiler', $compiler);
$compiler->anonymousComponentPath($repoRoot.'/vendor/filament/filament/resources/views/components', 'filament-panels');
$compiler->anonymousComponentPath($repoRoot.'/vendor/filament/widgets/resources/views/components', 'filament-widgets');
$compiler->anonymousComponentPath($repoRoot.'/vendor/filament/support/resources/views/components', 'filament');

$summary = [
    'totalTemplates' => count($templates),
    'publicBlockTemplates' => 0,
    'compiledOk' => 0,
    'lintErrors' => [],
    'unsafeJsInterpolation' => [],
    'unescapedOutput' => [],
    'missingViewport' => [],
    'templateGuardErrors' => [],
];

try {
    foreach ($templates as $index => $absPath) {
        $relPath = ltrim(str_replace($repoRoot, '', $absPath), '/');
        $source = (string) file_get_contents($absPath);

        // 1. Compile via BladeCompiler and syntax-check with php -l.
        $compiledPhp = $compiler->compileString($source);
        $compiledFile = sprintf('%s/%03d_%s.php', $tempDir, $index, hash('sha256', $relPath));
        file_put_contents($compiledFile, $compiledPhp);

        $lintOutput = [];
        $lintCode = 0;
        exec('php -l '.escapeshellarg($compiledFile).' 2>&1', $lintOutput, $lintCode);
        if ($lintCode !== 0) {
            $summary['lintErrors'][] = [
                'file' => $relPath,
                'message' => trim(implode(' ', $lintOutput)),
            ];
        } else {
            $summary['compiledOk']++;
        }

        // Preserve line numbers when stripping Blade and HTML comments.
        $maskComments = static fn (string $raw): string => (string) preg_replace_callback(
            '/\{\{--.*?--\}\}|<!--.*?-->/s',
            static fn (array $m): string => preg_replace('/[^\n]/', ' ', $m[0]) ?? '',
            $raw,
        );
        $activeSource = $maskComments($source);

        // 2. Scan for unsafe single-quoted JS interpolation inside wire:/x-/on* attributes.
        if (preg_match_all(
            '/\b((?:wire:[a-z0-9_.:-]+|x-[a-z0-9_.:-]+|on[a-z]+))\s*=\s*"([^"]*)"/is',
            $activeSource,
            $attrMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        ) > 0) {
            foreach ($attrMatches as $match) {
                $attrName = $match[1][0];
                $attrValue = $match[2][0];
                $attrOffset = $match[0][1];
                if (preg_match("/'\\{\\{.*?\\}\\}'/s", $attrValue) === 1) {
                    $line = $lineNumberAt($activeSource, $attrOffset);
                    $summary['unsafeJsInterpolation'][] = [
                        'file' => $relPath,
                        'line' => $line,
                        'attribute' => $attrName,
                        'snippet' => trim($match[0][0]),
                    ];
                }
            }
        }

        // 3. Scan for unescaped {!! ... !!} outside reviewed allowlist.
        if (preg_match_all('/\{!!\s*(.*?)\s*!!\}/s', $activeSource, $rawMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            $allowed = REVIEWED_RAW_OUTPUT_ALLOWLIST[$relPath] ?? [];
            foreach ($rawMatches as $match) {
                $snippet = trim($match[0][0]);
                if (in_array($snippet, $allowed, true)) {
                    continue;
                }
                $summary['unescapedOutput'][] = [
                    'file' => $relPath,
                    'line' => $lineNumberAt($activeSource, $match[0][1]),
                    'snippet' => $snippet,
                ];
            }
        }

        // 4. Full HTML documents must include <meta name="viewport" ...>.
        if (preg_match('/<!doctype\s+html|<html\b/i', $activeSource) === 1) {
            if (preg_match('/<meta\b[^>]*\bname\s*=\s*["\']viewport["\']/i', $activeSource) !== 1) {
                $summary['missingViewport'][] = [
                    'file' => $relPath,
                ];
            }
        }

        // 5. Public block templates must satisfy FlexCMS\Render\Internal\TemplateGuard.
        if ($isPublicBlockTemplate($relPath)) {
            $summary['publicBlockTemplates']++;
            try {
                TemplateGuard::assertSafeTemplate($source, $relPath);
            } catch (DomainException $e) {
                $summary['templateGuardErrors'][] = [
                    'file' => $relPath,
                    'error' => $e->getMessage(),
                ];
            }
        }
    }
} finally {
    Facade::setFacadeApplication(null);
    Facade::clearResolvedInstances();
    Container::setInstance(null);
    $removeDir($tempDir);
}

$totalIssues = count($summary['lintErrors'])
    + count($summary['unsafeJsInterpolation'])
    + count($summary['unescapedOutput'])
    + count($summary['missingViewport'])
    + count($summary['templateGuardErrors']);

$summary['totalIssues'] = $totalIssues;
$summary['reportOnly'] = $reportOnly;

if ($jsonOutput) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
} else {
    echo sprintf(
        "Blade Template QA: %d templates discovered, %d compiled & linted OK, %d public block templates checked\n",
        $summary['totalTemplates'],
        $summary['compiledOk'],
        $summary['publicBlockTemplates'],
    );
    echo sprintf("  Lint errors:              %d\n", count($summary['lintErrors']));
    echo sprintf("  Unsafe JS interpolation:  %d\n", count($summary['unsafeJsInterpolation']));
    echo sprintf("  Unescaped {!! !!} output: %d\n", count($summary['unescapedOutput']));
    echo sprintf("  Missing viewport meta:    %d\n", count($summary['missingViewport']));
    echo sprintf("  TemplateGuard errors:     %d\n", count($summary['templateGuardErrors']));

    foreach ($summary['lintErrors'] as $item) {
        echo "  [LINT] {$item['file']}: {$item['message']}\n";
    }
    foreach ($summary['unsafeJsInterpolation'] as $item) {
        echo "  [ATTR] {$item['file']}:{$item['line']} ({$item['attribute']}) {$item['snippet']}\n";
    }
    foreach ($summary['unescapedOutput'] as $item) {
        echo "  [RAW]  {$item['file']}:{$item['line']} {$item['snippet']}\n";
    }
    foreach ($summary['missingViewport'] as $item) {
        echo "  [VIEW] {$item['file']}: missing <meta name=\"viewport\">\n";
    }
    foreach ($summary['templateGuardErrors'] as $item) {
        echo "  [GUARD] {$item['file']}: {$item['error']}\n";
    }

    if ($totalIssues === 0) {
        echo "OK: all Blade templates passed.\n";
    } elseif ($reportOnly) {
        echo "REPORT-ONLY: {$totalIssues} issue(s) reported.\n";
    } else {
        echo "FAIL: {$totalIssues} issue(s) detected.\n";
    }
}

exit(($reportOnly || $totalIssues === 0) ? 0 : 1);
