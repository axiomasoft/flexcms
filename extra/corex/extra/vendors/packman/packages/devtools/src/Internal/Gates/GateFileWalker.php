<?php

declare(strict_types=1);

namespace Packman\DevTools\Internal\Gates;

use LogicException;
use Packman\Attributes\Internal;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Shared file walker and AST helper reused across devtools quality gates.
 *
 * Inside an active {@see GateRunCache} run, parsed and name-resolved trees are
 * shared read-only for the duration of that run and released on completion.
 * Outside a run, standalone callers receive compressed/cloned copies so caller
 * mutations never affect subsequent reads.
 */
#[Internal]
final class GateFileWalker
{
    private readonly Parser $parser;

    /**
     * Compressed, unresolved statement lists. Null means the parser produced no statements.
     *
     * @var array<string, string|null>
     */
    private static array $statements = [];

    /** @var array<string, list<string>> */
    private static array $imports = [];

    /** @var array<string, list<string>> */
    private static array $internals = [];

    /** @var array<string, list<string>> */
    private static array $referenced = [];

    /** @var array<string, string|null> */
    private static array $resolved = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
    }

    /** Clears parsed trees and cached symbol lists. */
    public static function flushCaches(): void
    {
        self::$statements = [];
        self::$imports = [];
        self::$internals = [];
        self::$referenced = [];
        self::$resolved = [];
    }

    /** @return list<string> */
    public function phpFiles(string $directory): array
    {
        return $this->filesByExtension($directory, 'php');
    }

    /** @return list<string> */
    public function filesByExtension(string $directory, string $extension): array
    {
        $runCache = GateRunCache::current();
        $cacheKey = $directory."\0".$extension;

        if ($runCache !== null && array_key_exists($cacheKey, $runCache->filesByDirExt)) {
            return $runCache->filesByDirExt[$cacheKey];
        }

        if (! is_dir($directory)) {
            if ($runCache !== null) {
                $runCache->filesByDirExt[$cacheKey] = [];
            }

            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        if ($runCache !== null) {
            $runCache->filesByDirExt[$cacheKey] = $files;
        }

        return $files;
    }

    public function relativePath(string $rootPath, string $fullPath): string
    {
        $prefix = rtrim($rootPath, '/').'/';

        return str_starts_with($fullPath, $prefix)
            ? substr($fullPath, strlen($prefix))
            : $fullPath;
    }

    public function rawContents(string $phpFile): ?string
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null && array_key_exists($phpFile, $runCache->rawContents)) {
            return $runCache->rawContents[$phpFile];
        }

        $code = file_get_contents($phpFile);
        $result = is_string($code) ? $code : null;

        if ($runCache !== null) {
            $runCache->rawContents[$phpFile] = $result;
        }

        return $result;
    }

    /** @return ?list<Stmt> */
    public function parseAst(string $phpFile): ?array
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null) {
            return $this->runParsedStatements($runCache, $phpFile);
        }

        $source = $this->source($phpFile);

        if ($source === null) {
            return null;
        }

        return $this->statements($source['key'], $source['code']);
    }

    /**
     * Name-resolved statements. The resolved tree is cached once per source hash
     * and every standalone caller receives its own copy.
     *
     * @return ?list<Stmt>
     */
    public function resolvedAst(string $phpFile): ?array
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null) {
            return $this->runResolvedStatements($runCache, $phpFile);
        }

        $source = $this->source($phpFile);

        if ($source === null) {
            return null;
        }

        return $this->resolvedStatements($source['key'], $source['code']);
    }

    /** @return list<string> */
    public function importedSymbols(string $phpFile): array
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null) {
            if (array_key_exists($phpFile, $runCache->imports)) {
                return $runCache->imports[$phpFile];
            }

            $ast = array_key_exists($phpFile, $runCache->resolvedAsts)
                ? $runCache->resolvedAsts[$phpFile]
                : $this->runParsedStatements($runCache, $phpFile);

            if ($ast === null) {
                return $runCache->imports[$phpFile] = [];
            }

            $imports = [];
            $this->collectUseNodes($ast, $imports);

            return $runCache->imports[$phpFile] = array_values(array_unique($imports));
        }

        $source = $this->source($phpFile);

        if ($source === null) {
            return [];
        }

        $key = $source['key'];

        if (array_key_exists($key, self::$imports)) {
            return self::$imports[$key];
        }

        $ast = $this->statements($key, $source['code']);

        if ($ast === null) {
            self::$imports[$key] = [];

            return [];
        }

        $imports = [];
        $this->collectUseNodes($ast, $imports);
        self::$imports[$key] = array_values(array_unique($imports));

        return self::$imports[$key];
    }

    /** @return list<string> */
    public function referencedSymbols(string $phpFile): array
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null) {
            if (array_key_exists($phpFile, $runCache->referenced)) {
                return $runCache->referenced[$phpFile];
            }

            $ast = $this->runResolvedStatements($runCache, $phpFile);

            return $runCache->referenced[$phpFile] = $ast === null ? [] : $this->extractReferencedSymbols($ast);
        }

        $source = $this->source($phpFile);

        if ($source === null) {
            return [];
        }

        $key = $source['key'];

        if (array_key_exists($key, self::$referenced)) {
            return self::$referenced[$key];
        }

        $ast = $this->resolvedStatements($key, $source['code']);

        if ($ast === null) {
            self::$referenced[$key] = [];

            return [];
        }

        self::$referenced[$key] = $this->extractReferencedSymbols($ast);

        return self::$referenced[$key];
    }

    /** @return list<string> */
    public function internalSymbols(string $phpFile): array
    {
        $runCache = GateRunCache::current();

        if ($runCache !== null) {
            if (array_key_exists($phpFile, $runCache->internals)) {
                return $runCache->internals[$phpFile];
            }

            $code = $this->rawContents($phpFile);

            if ($code === null || $code === '' || ! str_contains($code, 'Internal')) {
                return $runCache->internals[$phpFile] = [];
            }

            $ast = $this->runResolvedStatements($runCache, $phpFile);

            return $runCache->internals[$phpFile] = $ast === null ? [] : $this->extractInternalSymbols($ast);
        }

        $source = $this->source($phpFile);

        if ($source === null) {
            return [];
        }

        $key = $source['key'];

        if (array_key_exists($key, self::$internals)) {
            return self::$internals[$key];
        }

        if (! str_contains($source['code'], 'Internal')) {
            return self::$internals[$key] = [];
        }

        $ast = $this->resolvedStatements($key, $source['code']);

        if ($ast === null) {
            self::$internals[$key] = [];

            return [];
        }

        self::$internals[$key] = $this->extractInternalSymbols($ast);

        return self::$internals[$key];
    }

    /**
     * @param  list<Stmt>  $ast
     * @return list<string>
     */
    private function extractReferencedSymbols(array $ast): array
    {
        /** @var list<FullyQualified> $names */
        $names = (new NodeFinder)->findInstanceOf($ast, FullyQualified::class);
        $symbols = [];

        foreach ($names as $name) {
            $fqcn = $name->toString();

            if (! in_array(strtolower($fqcn), ['self', 'parent', 'static'], true)) {
                $symbols[] = $fqcn;
            }
        }

        return array_values(array_unique($symbols));
    }

    /**
     * @param  list<Stmt>  $ast
     * @return list<string>
     */
    private function extractInternalSymbols(array $ast): array
    {
        $types = (new NodeFinder)->findInstanceOf($ast, ClassLike::class);
        $internal = [];

        foreach ($types as $type) {
            if ($type->namespacedName === null) {
                continue;
            }

            foreach ($type->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if ($attribute->name->toString() === Internal::class) {
                        $internal[] = $type->namespacedName->toString();
                    }
                }
            }
        }

        return $internal;
    }

    /**
     * @return list<Stmt>|null
     */
    private function runParsedStatements(GateRunCache $runCache, string $phpFile): ?array
    {
        if (array_key_exists($phpFile, $runCache->parsedAsts)) {
            return $runCache->parsedAsts[$phpFile];
        }

        $code = $this->rawContents($phpFile);

        if ($code === null || $code === '') {
            return $runCache->parsedAsts[$phpFile] = null;
        }

        $parsed = $this->parser->parse($code);

        return $runCache->parsedAsts[$phpFile] = $parsed === null ? null : array_values($parsed);
    }

    /**
     * @return list<Stmt>|null
     */
    private function runResolvedStatements(GateRunCache $runCache, string $phpFile): ?array
    {
        if (array_key_exists($phpFile, $runCache->resolvedAsts)) {
            return $runCache->resolvedAsts[$phpFile];
        }

        if (array_key_exists($phpFile, $runCache->parsedAsts)) {
            $base = $runCache->parsedAsts[$phpFile];

            if ($base === null) {
                return $runCache->resolvedAsts[$phpFile] = null;
            }

            $traverser = new NodeTraverser(new CloningVisitor, new NameResolver);
            $traversed = $traverser->traverse($base);
        } else {
            $code = $this->rawContents($phpFile);

            if ($code === null || $code === '') {
                return $runCache->resolvedAsts[$phpFile] = null;
            }

            $parsed = $this->parser->parse($code);

            if ($parsed === null) {
                return $runCache->resolvedAsts[$phpFile] = null;
            }

            $traversed = new NodeTraverser(new NameResolver)->traverse(array_values($parsed));
        }

        $resolved = [];

        foreach ($traversed as $node) {
            if ($node instanceof Stmt) {
                $resolved[] = $node;
            }
        }

        return $runCache->resolvedAsts[$phpFile] = $resolved;
    }

    /**
     * @param  array<Stmt>  $stmts
     * @param  list<string>  $imports
     */
    private function collectUseNodes(array $stmts, array &$imports): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_) {
                $this->collectUseNodes($stmt->stmts, $imports);

                continue;
            }

            if ($stmt instanceof Use_ && $stmt->type === Use_::TYPE_NORMAL) {
                foreach ($stmt->uses as $use) {
                    $imports[] = $use->name->toString();
                }

                continue;
            }

            if ($stmt instanceof GroupUse && $stmt->type === Use_::TYPE_NORMAL) {
                $prefix = $stmt->prefix->toString();
                foreach ($stmt->uses as $use) {
                    if ($use->type === Use_::TYPE_NORMAL || $use->type === Use_::TYPE_UNKNOWN) {
                        $imports[] = $prefix.'\\'.$use->name->toString();
                    }
                }
            }
        }
    }

    /**
     * Empty and unreadable files are not cached, so a later write is parsed.
     *
     * @return array{key: string, code: string}|null
     */
    private function source(string $phpFile): ?array
    {
        $code = file_get_contents($phpFile);

        if (! is_string($code) || $code === '') {
            return null;
        }

        return [
            'key' => self::cacheKey($phpFile, $code),
            'code' => $code,
        ];
    }

    private static function cacheKey(string $phpFile, string $contents): string
    {
        $path = realpath($phpFile);

        if ($path === false) {
            $path = $phpFile;
        }

        return $path."\0".hash('xxh128', $contents);
    }

    /**
     * @return list<Stmt>|null
     */
    private function resolvedStatements(string $key, string $code): ?array
    {
        if (array_key_exists($key, self::$resolved)) {
            return self::decodeStatements(self::$resolved[$key]);
        }

        $ast = $this->statements($key, $code);

        if ($ast === null) {
            self::$resolved[$key] = null;

            return null;
        }

        $resolved = [];
        foreach (new NodeTraverser(new NameResolver)->traverse($ast) as $node) {
            if ($node instanceof Stmt) {
                $resolved[] = $node;
            }
        }

        self::cacheStatements(self::$resolved, $key, $resolved);

        return $resolved;
    }

    /**
     * @return list<Stmt>|null
     */
    private function statements(string $key, string $code): ?array
    {
        if (array_key_exists($key, self::$statements)) {
            return self::decodeStatements(self::$statements[$key]);
        }

        $parsed = $this->parser->parse($code);
        $statements = $parsed === null ? null : array_values($parsed);
        self::cacheStatements(self::$statements, $key, $statements);

        return $statements;
    }

    /**
     * @param  array<string, string|null>  $cache
     * @param  list<Stmt>|null  $statements
     */
    private static function cacheStatements(array &$cache, string $key, ?array $statements): void
    {
        if ($statements === null) {
            $cache[$key] = null;

            return;
        }

        if (function_exists('gzdeflate')) {
            $compressed = gzdeflate(serialize($statements), 1);

            if ($compressed !== false) {
                $cache[$key] = $compressed;
            }
        }
    }

    /**
     * @return list<Stmt>|null
     */
    private static function decodeStatements(?string $compressed): ?array
    {
        if ($compressed === null) {
            return null;
        }

        // Only statement lists serialized by this process reach this cache.
        $serialized = gzinflate($compressed);
        $statements = $serialized === false ? false : unserialize($serialized);

        if (! is_array($statements)) {
            throw new LogicException('Unable to read the cached PHP statements.');
        }

        $decoded = [];
        foreach ($statements as $statement) {
            if (! $statement instanceof Stmt) {
                throw new LogicException('Unable to read a cached PHP statement.');
            }

            $decoded[] = $statement;
        }

        return $decoded;
    }
}
