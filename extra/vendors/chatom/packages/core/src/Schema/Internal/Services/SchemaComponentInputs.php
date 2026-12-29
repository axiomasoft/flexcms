<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Schema\Contracts\SchemaComponent;
use LogicException;
use Packman\Attributes\Internal;
use ReflectionClass;

/** Pure cache-input identity; it does not hold factories or evaluate appliesTo(). */
#[Internal]
final class SchemaComponentInputs
{
    /**
     * @param  list<SchemaComponent>  $components
     * @return list<array<string, mixed>>
     */
    public static function fingerprintPayload(array $components, DefinitionsCodec $codec): array
    {
        $inputs = [];
        foreach ($components as $component) {
            $sources = [];
            self::source(new ReflectionClass($component), $sources);
            foreach ($component->steps() as $class) {
                self::source(new ReflectionClass($class), $sources);
            }
            ksort($sources);
            $inputs[] = [
                'value' => $codec->encode($component),
                'id' => $component->id(),
                'tables' => $component->tables(),
                'steps' => $component->steps(),
                'depends_on' => $component->dependsOn(),
                'sources' => $sources,
            ];
        }

        return $inputs;
    }

    /**
     * @param  ReflectionClass<covariant object>  $class
     * @param  array<string, string>  $sources
     */
    private static function source(ReflectionClass $class, array &$sources): void
    {
        if (isset($sources[$class->getName()])) {
            return;
        }
        $file = $class->getFileName();
        $hash = $file === false ? false : hash_file('sha256', $file);

        if ($hash === false) {
            throw new LogicException('Cannot fingerprint schema source '.$class->getName());
        }
        $sources[$class->getName()] = $hash;
        $parent = $class->getParentClass();

        if ($parent !== false) {
            self::source($parent, $sources);
        }
        foreach ($class->getTraits() as $trait) {
            self::source($trait, $sources);
        }
    }
}
