<?php

declare(strict_types=1);

namespace Packman\DevTools\Scaffold;

use InvalidArgumentException;
use Packman\Attributes\Api;

/** Value object resolving target relative paths, PSR-4 namespaces, composer names, and class names for MakeCommand. */
#[Api(since: '1.0')]
final readonly class Place
{
    /** @var array<string, string> */
    public const array DEFAULT_VENDOR_NAMESPACES = [
        'axiomasoft' => 'Packman',
    ];

    private const string NAMESPACE_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/';

    private const string TABLE_PREFIX_PATTERN = '/\A[a-z][a-z0-9_]{1,15}\z/';

    public function __construct(
        public string $vendor,
        public string $slug,
        public string $composerName,
        public string $namespace,
        public string $classPrefix,
        public string $tablePrefix,
        public string $pluginId,
        public string $relativeDirectory,
    ) {}

    /**
     * @param  array<string, string>  $vendorNamespaces
     */
    public static function fromInput(
        string $name,
        ?string $vendorOverride = null,
        ?string $baseDirectory = 'packages',
        array $vendorNamespaces = self::DEFAULT_VENDOR_NAMESPACES,
        ?string $namespaceOverride = null,
        ?string $tablePrefixOverride = null,
        string $defaultVendor = 'axiomasoft',
    ): self {
        $clean = trim($name);

        if (str_contains($clean, '/')) {
            [$rawVendor, $rawSlug] = explode('/', $clean, 2);
            $vendor = self::kebab($vendorOverride ?? $rawVendor);
            $slug = self::kebab($rawSlug);
        } else {
            $vendor = self::kebab($vendorOverride ?? $defaultVendor);
            $slug = self::kebab($clean);
        }

        $shortSlug = str_starts_with($slug, 'packman-') ? substr($slug, 8) : $slug;
        $studlySlug = self::studly($shortSlug);
        $mappedVendor = $vendorNamespaces[$vendor] ?? null;
        $studlyVendor = is_string($mappedVendor) && trim($mappedVendor, '\\') !== ''
            ? trim($mappedVendor, '\\')
            : self::studly($vendor);

        if ($namespaceOverride !== null) {
            $trimmedNamespace = trim($namespaceOverride, '\\');

            if (preg_match(self::NAMESPACE_PATTERN, $trimmedNamespace) !== 1) {
                throw new InvalidArgumentException("Invalid PSR-4 namespace [{$namespaceOverride}].");
            }

            $namespace = $trimmedNamespace;
        } else {
            $namespace = $studlyVendor.'\\'.$studlySlug;
        }

        if ($tablePrefixOverride !== null) {
            $normalizedPrefix = rtrim(strtolower(trim($tablePrefixOverride)), '_');

            if (preg_match(self::TABLE_PREFIX_PATTERN, $normalizedPrefix) !== 1) {
                throw new InvalidArgumentException("Invalid table prefix [{$tablePrefixOverride}]; expected 2..16 lowercase alphanumeric/underscore characters starting with a letter.");
            }

            $tablePrefix = $normalizedPrefix;
        } else {
            $cleanedPrefix = preg_replace('/[^a-z]/', '', strtolower($shortSlug));
            $prefixLetters = is_string($cleanedPrefix) && $cleanedPrefix !== '' ? $cleanedPrefix : 'pm';
            $tablePrefix = substr($prefixLetters, 0, 2);

            if (strlen($tablePrefix) < 2) {
                $tablePrefix = str_pad($tablePrefix, 2, 'x');
            }
        }

        $dirPrefix = $baseDirectory !== null && trim($baseDirectory, '/') !== ''
            ? trim($baseDirectory, '/').'/'
            : '';

        return new self(
            vendor: $vendor,
            slug: $slug,
            composerName: $vendor.'/'.$slug,
            namespace: $namespace,
            classPrefix: $studlySlug,
            tablePrefix: $tablePrefix,
            pluginId: "{$vendor}.{$slug}",
            relativeDirectory: $dirPrefix.$shortSlug,
        );
    }

    public static function fromDirectory(string $directory, string $namespace): self
    {
        $cleanDir = rtrim($directory, '/');
        $cleanNamespace = trim($namespace, '\\');
        $segments = explode('\\', $cleanNamespace);
        $vendorSegment = $segments[0] !== '' ? $segments[0] : 'App';
        $lastSegment = $segments[count($segments) - 1] !== '' ? $segments[count($segments) - 1] : 'Package';
        $vendor = self::kebab($vendorSegment);
        $slug = self::kebab($lastSegment);
        $cleanedPrefix = preg_replace('/[^a-z]/', '', strtolower($slug));
        $prefixLetters = is_string($cleanedPrefix) && $cleanedPrefix !== '' ? $cleanedPrefix : 'pm';
        $tablePrefix = str_pad(substr($prefixLetters, 0, 2), 2, 'x');

        return new self(
            vendor: $vendor,
            slug: $slug,
            composerName: $vendor.'/'.$slug,
            namespace: $cleanNamespace,
            classPrefix: self::studly($lastSegment),
            tablePrefix: $tablePrefix,
            pluginId: "{$vendor}.{$slug}",
            relativeDirectory: $cleanDir,
        );
    }

    public function directory(): string
    {
        return $this->relativeDirectory;
    }

    public function in(string $relative): self
    {
        $clean = trim(str_replace('\\', '/', $relative), '/');

        if ($clean === '') {
            return $this;
        }

        $subNamespace = implode('\\', explode('/', $clean));

        return self::fromDirectory(
            rtrim($this->relativeDirectory, '/').'/'.$clean,
            $this->namespace !== '' ? $this->namespace.'\\'.$subNamespace : $subNamespace,
        );
    }

    public function file(string $class): string
    {
        return rtrim($this->relativeDirectory, '/').'/'.$class.'.php';
    }

    /** @return class-string */
    public function fqcn(string $class): string
    {
        /** @var class-string $name */
        $name = ($this->namespace !== '' ? $this->namespace.'\\' : '').ltrim($class, '\\');

        return $name;
    }

    private static function kebab(string $value): string
    {
        $converted = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $value) ?? $value;
        $converted = preg_replace('/[^a-zA-Z0-9-]+/', '-', $converted) ?? $converted;
        $trimmed = trim(strtolower($converted), '-');

        return $trimmed !== '' ? $trimmed : 'package';
    }

    private static function studly(string $value): string
    {
        $split = preg_split('/[-_.\s]+/', $value);
        $words = is_array($split) ? $split : [$value];
        $parts = array_map(static fn (string $word): string => ucfirst(strtolower($word)), array_filter($words, static fn (string $w): bool => $w !== ''));
        $joined = implode('', $parts);

        return $joined !== '' ? $joined : 'Package';
    }
}
