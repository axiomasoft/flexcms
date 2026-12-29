<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\CompileContext;

/**
 * Stage 1 of compilation: every registered section over its config subtree, then the closed-schema check
 * and the production guard. Pure — no container, no framework config — so it is unit-tested directly.
 * All problems of all sections are thrown together in one InvalidConfigurationException.
 */
#[Internal]
final class SectionCompiler
{
    /**
     * @param  list<ConfigSection>  $sections
     * @param  array<string, mixed>  $roots  config file key => its array ('chatom' => [...], 'chatom-example' => [...])
     */
    public function compile(array $sections, array $roots, CompileContext $context): CompiledSections
    {
        $journal = new CompileJournal;
        $settings = [];

        foreach ($sections as $section) {
            $key = $section->key();
            $class = $section->settingsClass();

            if (array_key_exists($class, $settings)) {
                $journal->problem($key, "settings class {$class} is produced by two sections");

                continue;
            }
            $subtree = $this->subtree($roots, $key);

            if (! is_array($subtree)) {
                $journal->problem($key, 'must be an array, got '.get_debug_type($subtree));
                $subtree = [];
            }
            $prefix = '';
            foreach (explode('.', $key) as $segment) {
                $prefix = ltrim("{$prefix}.{$segment}", '.');
                $journal->container($prefix);
            }
            $object = $section->compile(new JournalingConfigReader($key, $subtree, $journal, $context));

            if (! $object instanceof $class) {
                $journal->problem($key, $section::class.'::compile() must return '.$class.', got '.$object::class);

                continue;
            }
            $settings[$class] = $object;
        }

        foreach ($this->rootsOf($sections) as $root) {
            self::reportUnknown($roots[$root] ?? [], $root, $journal);
        }

        if ($context->isProduction() && ! $context->allowUnsafe) {
            foreach ($journal->unsafePaths() as $path) {
                $journal->problem($path, 'unsafe setting is not allowed in production (set chatom.unsafe.allow_in_production / CHATOM_ALLOW_UNSAFE=true to accept the risk)');
            }
        }

        $problems = $journal->problems();

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }

        return new CompiledSections($settings, $journal->schema(), $journal->unsafePaths());
    }

    /** @param array<string, mixed> $roots */
    private function subtree(array $roots, string $key): mixed
    {
        $node = $roots;
        foreach (explode('.', $key) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return [];
            }
            $node = $node[$segment];
        }

        return $node ?? [];
    }

    /**
     * @param  list<ConfigSection>  $sections
     * @return list<string>
     */
    private function rootsOf(array $sections): array
    {
        $roots = [];
        foreach ($sections as $section) {
            $roots[explode('.', $section->key())[0]] = true;
        }

        return array_keys($roots);
    }

    private static function reportUnknown(mixed $node, string $path, CompileJournal $journal): void
    {
        if ($journal->isConsumed($path)) {
            return;
        }

        if (! $journal->isContainer($path)) {
            $journal->problem($path, 'unknown key'.self::suggestion($path, $journal));

            return;
        }

        if (! is_array($node) || array_is_list($node)) {
            return; // a container that is empty or not an array: the reading section already reported the type
        }
        foreach ($node as $key => $child) {
            self::reportUnknown($child, "{$path}.{$key}", $journal);
        }
    }

    private static function suggestion(string $path, CompileJournal $journal): string
    {
        $cut = strrpos($path, '.');

        if ($cut === false) {
            return '';
        }
        $name = substr($path, $cut + 1);
        $best = null;
        $bestDistance = 4;
        foreach ($journal->knownChildren(substr($path, 0, $cut)) as $candidate) {
            $distance = levenshtein($name, $candidate);

            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$candidate, $distance];
            }
        }

        return $best === null ? '' : " (did you mean \"{$best}\"?)";
    }
}
