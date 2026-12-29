<?php

declare(strict_types=1);

namespace Packman\DevTools\Internal\Gates;

use Closure;
use Packman\Attributes\Internal;
use Packman\DevTools\Data\Surface\SurfaceReport;
use Packman\DevTools\Gates\Runner\GateRunner;
use PhpParser\Node\Stmt;

/**
 * Run-scoped read-only cache shared across quality gates during a single {@see GateRunner} execution.
 *
 * Cleared automatically in `finally` when the run finishes so AST trees and file contents are never retained statically.
 */
#[Internal]
final class GateRunCache
{
    /** @var list<self> */
    private static array $stack = [];

    /** @var array<string, list<string>> */
    public array $filesByDirExt = [];

    /** @var array<string, string|null> */
    public array $rawContents = [];

    /** @var array<string, list<Stmt>|null> */
    public array $parsedAsts = [];

    /** @var array<string, list<Stmt>|null> */
    public array $resolvedAsts = [];

    /** @var array<string, list<string>> */
    public array $imports = [];

    /** @var array<string, list<string>> */
    public array $referenced = [];

    /** @var array<string, list<string>> */
    public array $internals = [];

    /** @var array<string, array<string, mixed>> */
    public array $composerJson = [];

    /** @var array<string, SurfaceReport> */
    public array $surfaceReports = [];

    /** @var array<string, ?string> */
    public array $sourceFiles = [];

    /**
     * @template T
     *
     * @param  Closure(self): T  $callback
     * @return T
     */
    public static function run(Closure $callback): mixed
    {
        $cache = new self;
        self::$stack[] = $cache;

        try {
            return $callback($cache);
        } finally {
            array_pop(self::$stack);
            $cache->clear();
        }
    }

    public static function current(): ?self
    {
        $count = count(self::$stack);

        return $count > 0 ? self::$stack[$count - 1] : null;
    }

    private function clear(): void
    {
        $this->filesByDirExt = [];
        $this->rawContents = [];
        $this->parsedAsts = [];
        $this->resolvedAsts = [];
        $this->imports = [];
        $this->referenced = [];
        $this->internals = [];
        $this->composerJson = [];
        $this->surfaceReports = [];
        $this->sourceFiles = [];
    }
}
