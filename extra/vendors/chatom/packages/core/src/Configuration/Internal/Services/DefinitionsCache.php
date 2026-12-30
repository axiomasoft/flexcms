<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Support\Internal\Values;
use Composer\InstalledVersions;
use JsonException;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Config\Data\CompileContext;
use ReflectionClass;
use Throwable;

/**
 * bootstrap/cache/chatom.php: the compiled RuntimeDefinitions plus the fingerprint of every input they were
 * compiled from, including the installed chatom package versions. A cache whose fingerprint differs from the
 * live inputs, or that no longer decodes against the installed code, is ignored (and definitions are compiled
 * as without a cache), so a forgotten `chatom:optimize` after a config change or package update never serves
 * stale settings.
 */
#[Internal]
final readonly class DefinitionsCache
{
    public const int FORMAT = 7;

    public function __construct(
        private string $path,
        private DefinitionsCodec $codec = new DefinitionsCodec,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @param  array<string, mixed>  $roots
     * @param  list<class-string>  $sectionClasses
     * @param  list<array<string, mixed>>  $schemaInputs  SchemaComponentInputs::fingerprintPayload()
     * @param  mixed  $plugins  the codec-encoded CompiledPluginGraph
     */
    public static function fingerprint(array $roots, array $sectionClasses, CompileContext $context, array $schemaInputs = [], mixed $plugins = null): string
    {
        sort($sectionClasses);

        try {
            $json = json_encode(
                self::canonical(['format' => self::FORMAT, 'code' => self::codeVersions(), 'roots' => $roots, 'sections' => $sectionClasses, 'context' => (new DefinitionsCodec)->encode($context->toArray()), 'schema_components' => $schemaInputs, 'plugins' => $plugins]),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new LogicException('chatom config contains a value that is not config-cache safe (closure or object): '.$e->getMessage(), 0, $e);
        }

        return hash('sha256', $json);
    }

    /** The cached definitions when the file exists and matches $fingerprint; null otherwise. */
    public function read(string $fingerprint): ?RuntimeDefinitions
    {
        $data = $this->data();

        if ($data === null || ($data['fingerprint'] ?? null) !== $fingerprint) {
            return null;
        }

        try {
            $definitions = $this->codec->decode($data['definitions'] ?? null);
        } catch (Throwable) {
            // Written by other code (a package update without chatom:optimize): recompile instead of failing boot.
            return null;
        }

        return $definitions instanceof RuntimeDefinitions ? $definitions : null;
    }

    /**
     * The cached plugin graph when its compiler-input key matches: the loader uses it instead of instantiating the
     * plugins, then the definitions fingerprint (which includes the graph) decides whether stage 2 is reused.
     */
    public function graph(string $key): ?CompiledPluginGraph
    {
        $data = $this->data();
        $definitions = $data['definitions'] ?? null;
        $args = is_array($definitions) ? ($definitions['a'] ?? null) : null;
        $encoded = is_array($args) ? ($args['plugins'] ?? null) : null;

        if (! is_array($encoded) || ! is_array($encoded['a'] ?? null) || ($encoded['a']['key'] ?? null) !== $key) {
            return null;
        }

        try {
            $graph = $this->codec->decode($encoded);
        } catch (Throwable) {
            return null;
        }

        return $graph instanceof CompiledPluginGraph ? $graph : null;
    }

    /** @return array<string, mixed>|null */
    private function data(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }
        $data = require $this->path;

        return is_array($data) && ($data['format'] ?? null) === self::FORMAT ? Values::record($data) : null;
    }

    /** Encode, prove the round trip, then replace the file atomically. */
    public function write(RuntimeDefinitions $definitions, string $fingerprint): void
    {
        $encoded = $this->codec->encode($definitions);

        if ($this->codec->encode($this->codec->decode($encoded)) !== $encoded) {
            throw new LogicException('Compiled chatom definitions do not survive the cache round trip; refusing to write '.$this->path.'.');
        }
        $php = '<?php return '.var_export(['format' => self::FORMAT, 'fingerprint' => $fingerprint, 'definitions' => $encoded], true).';'.PHP_EOL;
        $dir = dirname($this->path);

        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new LogicException("Cannot create {$dir}.");
        }
        $tmp = tempnam($dir, 'chatom');

        // tempnam() creates 0600; the web server user may differ from the user running chatom:optimize.
        if ($tmp === false || file_put_contents($tmp, $php) === false || ! chmod($tmp, 0666 & ~umask()) || ! rename($tmp, $this->path)) {
            throw new LogicException("Cannot write {$this->path}.");
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
    }

    public function clear(): bool
    {
        return ! is_file($this->path) || unlink($this->path);
    }

    /**
     * Key of the plugin graph compiler inputs, computed without instantiating a plugin: the registered classes with a
     * hash of each class file (an app-local plugin edited in place), the disabled ids
     * and the version and reference of every installed Composer package (a plugin package updated without
     * chatom:optimize). A changed key recompiles the graph instead of serving a stale cache.
     *
     * @param  list<class-string>  $plugins
     * @param  list<string>  $disabled
     */
    public static function graphKey(array $plugins, array $disabled): string
    {
        $files = [];
        foreach ($plugins as $plugin) {
            $file = class_exists($plugin) ? new ReflectionClass($plugin)->getFileName() : false;
            $files[$plugin] = is_string($file) && is_file($file) ? hash_file('sha256', $file) : null;
        }
        ksort($files, SORT_STRING);
        sort($disabled, SORT_STRING);

        return hash('sha256', serialize([
            'format' => self::FORMAT,
            'plugins' => $files,
            'disabled' => $disabled,
            'packages' => self::installedPackages(),
        ]));
    }

    /** @return array<string, string> every installed non-root Composer package => version@reference */
    private static function installedPackages(): array
    {
        if (! class_exists(InstalledVersions::class)) {
            return [];
        }
        $root = InstalledVersions::getRootPackage()['name'];
        $versions = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if ($package === $root) {
                continue;
            }
            $versions[$package] = (InstalledVersions::getVersion($package) ?? '').'@'.(InstalledVersions::getReference($package) ?? '');
        }
        ksort($versions);

        return $versions;
    }

    /**
     * Version and source reference of every installed chatom package: code-derived defaults (presets, stage
     * graphs, settings shapes) change with them while the raw configuration stays the same.
     *
     * @return array<string, string>
     */
    public static function codeVersions(): array
    {
        if (! class_exists(InstalledVersions::class)) {
            return [];
        }
        $versions = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if ($package === 'axiomasoft/chatom' || str_starts_with($package, 'axiomasoft/chatom-')) {
                $versions[$package] = (InstalledVersions::getVersion($package) ?? '').'@'.(InstalledVersions::getReference($package) ?? '');
            }
        }
        ksort($versions);

        return $versions;
    }

    private static function canonical(mixed $value, int $depth = 1): mixed
    {
        if ($depth > 64) {
            throw new LogicException('chatom config exceeds maximum nesting depth.');
        }

        if (! is_array($value)) {
            if ($value !== null && ! is_scalar($value)) {
                throw new LogicException('chatom config contains a value that is not config-cache safe: '.get_debug_type($value));
            }

            return $value;
        }
        $value = array_map(static fn (mixed $item): mixed => self::canonical($item, $depth + 1), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
