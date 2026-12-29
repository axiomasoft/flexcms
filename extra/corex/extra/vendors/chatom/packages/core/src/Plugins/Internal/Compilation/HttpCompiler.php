<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Http\Internal\Routing\CompiledRouteContribution;
use Chatom\Http\RouteContribution;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar
 * @phpstan-import-type Declarations from PluginRegistrar
 */
#[Internal]
final readonly class HttpCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>|null  $installed
     * @return array{commands: list<class-string>, routeGroups: list<CompiledRouteContribution>}
     */
    public function compile(array $enabled, ?array $installed = null): array
    {
        $groups = [];
        $files = [];
        foreach ($installed ?? $enabled as $owner => $node) {
            foreach ($node['declarations']['routeGroups'] ?? [] as $index => $group) {
                $location = $node['class'].'::routeGroups['.$index.']';

                $group = $this->typedGroup($group, $owner.' '.$location);

                if (! $group instanceof RouteContribution) {
                    continue;
                }

                if (! str_starts_with($group->id, $owner.'.') || preg_match(PluginManifest::ID_PATTERN, $group->id) !== 1) {
                    $this->checks->problems[] = "HTTP_INVALID_GROUP {$owner} {$group->id} must belong to {$owner}";
                }
                $claimed = $this->checks->claim('route group', $group->id, $owner, $location);
                $root = $node['manifest']->resourceRoot;
                $package = $root === null ? false : realpath(dirname($root));
                $file = realpath($group->file);

                if (! str_starts_with($group->file, '/') || in_array('..', explode('/', str_replace('\\', '/', $group->file)), true)
                    || $file === false || ! is_file($file) || $root === null || ! is_dir($root) || $package === false
                    || ! str_starts_with($file, $package.DIRECTORY_SEPARATOR)) {
                    $this->checks->problems[] = "HTTP_INVALID_PATH {$owner} {$group->id} {$group->file}: absolute file inside package resourceRoot parent required; traversal/symlink escape forbidden";

                    continue;
                }

                if (isset($files[$file]) && $files[$file] !== $owner) {
                    $this->checks->problems[] = "HTTP_FILE_OWNER {$file} ({$files[$file]}, {$owner})";
                }
                $files[$file] = $owner;

                if (preg_match('#^(?:[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*)?$#D', $group->uriPrefix) !== 1
                    || in_array('..', explode('/', $group->uriPrefix), true)
                    || preg_match('/^[A-Za-z0-9_.-]*$/D', $group->namePrefix) !== 1) {
                    $this->checks->problems[] = "HTTP_INVALID_PREFIX {$owner} {$group->id}";
                }
                foreach ([$group->middleware, $group->requiresEndpointGroups] as $values) {
                    if (! $this->stringList($values)) {
                        $this->checks->problems[] = "HTTP_INVALID_GROUP {$owner} {$group->id} requires lists of nonempty strings";
                    }
                }

                if ($claimed) {
                    $groups[] = new CompiledRouteContribution($owner, $group->id, $file, $group->uriPrefix, $group->namePrefix, $group->middleware, $group->requiresEndpointGroups, isset($enabled[$owner]), fileHash: (string) hash_file('sha256', $file));
                }
            }
        }
        usort($groups, static fn (CompiledRouteContribution $a, CompiledRouteContribution $b): int => [$a->owner, $a->id] <=> [$b->owner, $b->id]);
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['commands'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'commands', $class, Command::class);
            }
        }

        $commands = [];

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['commands'] ?? [] as $value) {
                if (! $this->checks->claim('command', $value, $id)) {
                    continue;
                }

                if (class_exists($value)) {
                    $commands[] = $value;
                }
            }
        }

        return [
            'commands' => $commands,
            'routeGroups' => $groups,
        ];
    }

    private function typedGroup(mixed $value, string $location): ?RouteContribution
    {
        if (! $value instanceof RouteContribution) {
            $this->checks->problems[] = 'HTTP_INVALID_GROUP '.$location;

            return null;
        }

        return $value;
    }

    private function stringList(mixed $values): bool
    {
        return is_array($values) && array_is_list($values)
            && ! array_any($values, static fn (mixed $value): bool => ! is_string($value) || $value === '');
    }
}
