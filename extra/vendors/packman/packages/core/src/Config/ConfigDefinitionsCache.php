<?php

declare(strict_types=1);

namespace Packman\Config;

use Packman\Attributes\Api;
use Packman\Config\Data\CompileContext;
use Packman\Config\Internal\DefinitionsCache;
use Packman\Config\Internal\DefinitionsCodec;

/**
 * Pure-PHP compiled definitions cache facade with explicit package-prefix fingerprinting,
 * round-trip serialization verification, atomic replacement, and OPcache invalidation.
 */
#[Api(since: '1.1')]
final readonly class ConfigDefinitionsCache
{
    private DefinitionsCache $inner;

    /**
     * @param  list<string>  $packagePrefixes  Composer package name prefixes included in code version fingerprinting
     * @param  list<string>|null  $allowedNamespaces  Optional class namespace allowlist enforced on decode
     */
    public function __construct(
        string $path,
        array $packagePrefixes = ['axiomasoft/packman'],
        string $tempPrefix = 'packman',
        ?array $allowedNamespaces = null,
    ) {
        $this->inner = new DefinitionsCache(
            path: $path,
            codec: new DefinitionsCodec($allowedNamespaces),
            tempPrefix: $tempPrefix,
            packagePrefixes: $packagePrefixes,
        );
    }

    public function path(): string
    {
        return $this->inner->path();
    }

    /**
     * @param  array<string, mixed>  $roots
     * @param  list<class-string>  $sectionClasses
     * @param  list<array<string, mixed>>  $schemaInputs
     */
    public function computeFingerprint(
        array $roots,
        array $sectionClasses,
        CompileContext $context,
        array $schemaInputs = [],
        mixed $plugins = null,
    ): string {
        return $this->inner->computeFingerprint($roots, $sectionClasses, $context, $schemaInputs, $plugins);
    }

    /**
     * @param  array<string, mixed>  $roots
     * @param  list<class-string>  $sectionClasses
     * @param  list<array<string, mixed>>  $schemaInputs
     * @param  list<string>  $packagePrefixes
     */
    public static function fingerprint(
        array $roots,
        array $sectionClasses,
        CompileContext $context,
        array $schemaInputs = [],
        mixed $plugins = null,
        array $packagePrefixes = ['axiomasoft/packman'],
    ): string {
        return DefinitionsCache::fingerprint($roots, $sectionClasses, $context, $schemaInputs, $plugins, $packagePrefixes);
    }

    public function read(string $fingerprint): mixed
    {
        return $this->inner->read($fingerprint);
    }

    public function readEntry(string $argumentKey, string $expectedKey, string $expectedFingerprint): mixed
    {
        return $this->inner->readEntry($argumentKey, $expectedKey, $expectedFingerprint);
    }

    public function write(mixed $definitions, string $fingerprint): void
    {
        $this->inner->write($definitions, $fingerprint);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    /**
     * @param  list<class-string>  $plugins
     * @param  list<string>  $disabled
     */
    public static function graphKey(array $plugins, array $disabled): string
    {
        return DefinitionsCache::graphKey($plugins, $disabled);
    }

    /**
     * @param  list<string>  $packagePrefixes
     * @return array<string, string>
     */
    public static function codeVersions(array $packagePrefixes = ['axiomasoft/packman']): array
    {
        return DefinitionsCache::codeVersions($packagePrefixes);
    }
}
