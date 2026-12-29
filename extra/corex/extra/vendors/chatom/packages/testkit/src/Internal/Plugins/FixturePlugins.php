<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Plugins;

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Plugins\Plugins;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use ReflectionClass;

/** Test declarations become ordinary, immutable plugin classes, including their namespace and cache key. */
#[Internal]
final class FixturePlugins
{
    /**
     * @param  list<array{string, list<mixed>}>  $calls  registrar method and arguments
     * @return class-string<ExtensionPlugin>
     */
    public static function add(Application $app, string $namespace, array $calls, string $kind = 'fixture'): string
    {
        $encoded = ChatomConfig::encodeFixture($calls);
        $hash = hash('sha256', serialize([$kind, $namespace, $encoded]));
        $short = 'ChatomFixture'.$hash;
        $class = $namespace.'\\'.$short;

        if (! class_exists($class, false)) {
            $directory = sys_get_temp_dir().'/chatom-fixture-plugins-'.getmypid();

            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new LogicException('Cannot create fixture plugin directory.');
            }
            $data = var_export($encoded, true);
            $id = var_export('test.'.$kind.'-'.$hash, true);
            $code = strtr(<<<'PLUGIN'
<?php

declare(strict_types=1);

namespace {{namespace}};

final class {{class}} implements \Chatom\Plugins\Contracts\ChatomExtension, \Packman\Plugins\Contracts\Registry\ExtensionPlugin
{
    public function manifest(): \Packman\Plugins\Data\Plugin\PluginManifest
    {
        return new \Packman\Plugins\Data\Plugin\PluginManifest({{id}});
    }

    public function register(\Packman\Plugins\Laravel\PluginRegistrar $registrar): void {}

    public function contribute(\Chatom\Plugins\PluginRegistrar $registrar): void
    {
        foreach (\Chatom\Configuration\Testing\ChatomConfig::decodeFixture({{data}}) as [$method, $arguments]) {
            $registrar->$method(...$arguments);
        }
    }
}
PLUGIN, ['{{namespace}}' => $namespace, '{{class}}' => $short, '{{id}}' => $id, '{{data}}' => $data]);
            $path = $directory.'/'.$hash.'.php';

            if (file_put_contents($path, $code, LOCK_EX) === false) {
                throw new LogicException('Cannot write fixture plugin.');
            }
            require $path;
        }

        // Tests may deliberately change declarations after Testbench has booted.
        if (! $app instanceof Container) {
            throw new LogicException('Fixture plugins require a Laravel container.');
        }
        ChatomConfig::resetFixtures($app);
        Plugins::add($app, $class);

        /** @var class-string<ExtensionPlugin> $class */
        return $class;
    }

    /**
     * Namespace of a fixture contribution; global fixtures get an alias in a test-only namespace.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     */
    public static function namespaceOf(string &$class): string
    {
        $namespace = new ReflectionClass($class)->getNamespaceName();

        if ($namespace !== '') {
            return $namespace;
        }
        $alias = __NAMESPACE__.'\\Fixture'.hash('sha256', $class);

        if (! class_exists($alias, false)) {
            class_alias($class, $alias);
        }

        if (! is_a($alias, $class, true)) {
            throw new LogicException('Invalid fixture alias.');
        }
        $class = $alias;

        return __NAMESPACE__;
    }
}
