<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Quality;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Scans package PHP, SQL, JSON, TS, and TOML files for forbidden product or host literals.
 */
#[Api(since: '1.0')]
final readonly class ZeroLeakageGate implements QualityGate
{
    /** @var list<string> */
    private const array DEFAULT_EXTENSIONS = ['php', 'sql', 'json', 'ts', 'tsx', 'toml'];

    /** @var list<string> */
    private const array SKIPPED_DIRS = ['vendor', 'node_modules', '.git', 'build'];

    private GateFileWalker $walker;

    /**
     * @param  list<string>  $forbiddenLiterals
     * @param  list<string>  $forbiddenPatterns
     * @param  list<string>  $extensions
     */
    public function __construct(
        private array $forbiddenLiterals = [],
        private array $forbiddenPatterns = [],
        private array $extensions = self::DEFAULT_EXTENSIONS,
    ) {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'zero-leakage';
    }

    public function category(): string
    {
        return 'quality';
    }

    public function description(): string
    {
        return 'Scans package PHP/SQL/JSON/TS/TOML files for forbidden product or host literals.';
    }

    public function run(GateContext $context): GateResult
    {
        $config = $this->resolveConfig($context);
        $literals = $config['literals'];
        $patterns = $config['patterns'];
        $extensions = $config['extensions'];

        if ($literals === [] && $patterns === []) {
            return GateResult::pass($this->id(), $this->category(), ['No forbidden leakage literals configured.']);
        }

        $violations = [];

        foreach ($patterns as $pattern) {
            if (@preg_match($pattern, '') === false) {
                $violations[] = sprintf('Invalid zero-leakage regex pattern: %s', $pattern);
            }
        }

        if ($violations !== []) {
            return GateResult::fail($this->id(), $this->category(), $violations);
        }

        $scanned = 0;

        foreach ($context->config->packages as $package) {
            $pkgDir = $context->packageDirectory($package);

            foreach ($this->collectFiles($pkgDir, $extensions) as $file) {
                $scanned++;
                $rel = $this->walker->relativePath($context->rootPath, $file);
                $lines = @file($file, FILE_IGNORE_NEW_LINES);

                if ($lines === false) {
                    $violations[] = sprintf('[%s] Unable to read %s for zero-leakage scan.', $package->name, $rel);

                    continue;
                }

                foreach ($lines as $index => $line) {
                    $lineNumber = $index + 1;

                    foreach ($literals as $literal) {
                        if ($literal !== '' && stripos($line, $literal) !== false) {
                            $violations[] = sprintf(
                                '[%s] Forbidden literal "%s" detected in %s:%d.',
                                $package->name,
                                $literal,
                                $rel,
                                $lineNumber,
                            );
                        }
                    }

                    foreach ($patterns as $pattern) {
                        $matched = @preg_match($pattern, $line);

                        if ($matched === false) {
                            $violations[] = sprintf('[%s] Zero-leakage regex error on %s:%d.', $package->name, $rel, $lineNumber);
                        } elseif ($matched === 1) {
                            $violations[] = sprintf(
                                '[%s] Forbidden pattern %s matched in %s:%d.',
                                $package->name,
                                $pattern,
                                $rel,
                                $lineNumber,
                            );
                        }
                    }
                }
            }
        }

        return $violations === []
            ? GateResult::pass($this->id(), $this->category(), [sprintf('Verified zero forbidden literals across %d package files.', $scanned)])
            : GateResult::fail($this->id(), $this->category(), $violations);
    }

    /**
     * @return array{literals: list<string>, patterns: list<string>, extensions: list<string>}
     */
    private function resolveConfig(GateContext $context): array
    {
        $gateConfig = $context->config->gates['zero_leakage'] ?? [];
        $rawGate = is_array($gateConfig) ? $gateConfig : [];

        $literals = $this->forbiddenLiterals;
        $patterns = $this->forbiddenPatterns;
        $extensions = $this->extensions;

        foreach ([$context->config->gates['forbidden_literals'] ?? null, $rawGate['forbidden_literals'] ?? null] as $source) {
            if (is_array($source)) {
                foreach ($source as $entry) {
                    if (is_string($entry) && $entry !== '' && ! in_array($entry, $literals, true)) {
                        $literals[] = $entry;
                    }
                }
            }
        }

        foreach ([$context->config->gates['forbidden_patterns'] ?? null, $rawGate['forbidden_patterns'] ?? null] as $source) {
            if (is_array($source)) {
                foreach ($source as $entry) {
                    if (is_string($entry) && $entry !== '' && ! in_array($entry, $patterns, true)) {
                        $patterns[] = $entry;
                    }
                }
            }
        }

        if (is_array($rawGate['extensions'] ?? null) && $rawGate['extensions'] !== []) {
            $configuredExt = [];

            foreach ($rawGate['extensions'] as $ext) {
                if (is_string($ext) && $ext !== '') {
                    $configuredExt[] = ltrim(strtolower($ext), '.');
                }
            }

            if ($configuredExt !== []) {
                $extensions = array_values(array_unique($configuredExt));
            }
        }

        return [
            'literals' => $literals,
            'patterns' => $patterns,
            'extensions' => $extensions,
        ];
    }

    /**
     * @param  list<string>  $extensions
     * @return list<string>
     */
    private function collectFiles(string $directory, array $extensions): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $dirIterator = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $dirIterator,
            static function (SplFileInfo $current): bool {
                if ($current->isDir()) {
                    return ! in_array($current->getFilename(), self::SKIPPED_DIRS, true);
                }

                return true;
            },
        );

        $files = [];
        $iterator = new RecursiveIteratorIterator($filter);

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $ext = strtolower($file->getExtension());

            if (in_array($ext, $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }
}
