<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Compiler\Extender;
use Packman\Modules\Data\Compiler\NormalizedExtension;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Lifecycle\ModuleDependency;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Exceptions\Compiler\CompilationException;

/**
 * Compile-time checks — every failure here is a deploy failure, never a
 * warning. Called by RegistryCompiler before/while building the
 * CompiledRegistry.
 *
 * @internal spec: B-10 §5.2/§7.4 item 4
 */
#[Internal]
final class CompilationValidator
{
    /** @param list<ModuleManifest> $manifests */
    public function validateDependencyGraph(array $manifests): void
    {
        /** @var array<string, list<string>> $graph */
        $graph = [];

        foreach ($manifests as $manifest) {
            $graph[$manifest->composerName] = array_values(array_map(
                static fn (ModuleDependency $dependency): string => $dependency->package,
                array_filter($manifest->requires, static fn (ModuleDependency $dependency): bool => $dependency->kind === 'module'),
            ));
        }

        $this->assertGraphAcyclic(
            graph: $graph,
            onCycle: static fn (string $node, string $cycle): CompilationException => new CompilationException('Cyclic module dependency: '.$cycle),
        );
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     */
    public function validateRequiredFields(array $manifests): void
    {
        foreach ($manifests as $manifest) {
            if ($manifest->title === null) {
                throw CompilationException::missingTitle($manifest->composerName);
            }

            if ($manifest->tablePrefix === null
                && (($manifest->settings !== [] && $manifest->settingsNamespace === null)
                    || array_any($manifest->extenders, static fn (Extender $extender): bool => $extender instanceof Entity))
            ) {
                throw CompilationException::missingTablePrefix($manifest->composerName);
            }
        }
    }

    /** @param list<ModuleManifest> $manifests */
    public function validateTablePrefixes(array $manifests): void
    {
        /** @var array<string, string> $ownerByPrefix */
        $ownerByPrefix = [];

        foreach ($manifests as $manifest) {
            if ($manifest->tablePrefix === null) {
                continue;
            }

            $owner = $ownerByPrefix[$manifest->tablePrefix] ?? null;

            if ($owner !== null) {
                throw CompilationException::duplicateTablePrefix(prefix: $manifest->tablePrefix, firstModule: $owner, secondModule: $manifest->composerName);
            }

            $ownerByPrefix[$manifest->tablePrefix] = $manifest->composerName;
        }
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  list<string>  $installedPackages  composer names known installed beyond $manifests (e.g. host packages).
     */
    public function validateRequires(array $manifests, array $installedPackages): void
    {
        $installed = array_flip([...$installedPackages, ...array_map(
            static fn (ModuleManifest $manifest): string => $manifest->composerName,
            $manifests,
        )]);

        foreach ($manifests as $manifest) {
            foreach ($manifest->requires as $dep) {
                if ($dep->kind !== 'module') {
                    continue;
                }

                if (! isset($installed[$dep->package])) {
                    throw CompilationException::unmetRequirement(composerName: $manifest->composerName, missingDependency: $dep->package);
                }
            }
        }
    }

    /** @param list<ModuleManifest> $manifests */
    public function validateExtenderSet(array $manifests): void
    {
        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if (! $this->isKnownExtender($extender)) {
                    throw CompilationException::unknownExtender(composerName: $manifest->composerName, class: $extender::class);
                }
            }
        }
    }

    public function validateEntityHandleKnown(string $declaringComposerName, string $entityHandle, bool $known): void
    {
        if (! $known) {
            throw CompilationException::unknownEntityHandle(composerName: $declaringComposerName, entityHandle: $entityHandle);
        }
    }

    /**
     * @param  list<NormalizedExtension>  $records
     */
    public function validateNormalizedIdentities(array $records): void
    {
        /** @var array<string, NormalizedExtension> $seen */
        $seen = [];

        foreach ($records as $record) {
            $previous = $seen[$record->key()] ?? null;

            if ($previous !== null) {
                throw CompilationException::duplicateIdentity(
                    point: $record->point,
                    id: $record->id,
                    firstOwner: $previous->owner,
                    secondOwner: $record->owner,
                );
            }

            $seen[$record->key()] = $record;
        }
    }

    /**
     * @param  list<NormalizedExtension>  $records
     * @param  list<ModuleManifest>  $manifests
     * @return array{effective: list<NormalizedExtension>, replacements: list<array{point: string, target: string, replacement: string, owner: string}>}
     */
    public function applyReplacements(array $records, array $manifests): array
    {
        /** @var array<string, NormalizedExtension> $byKey */
        $byKey = [];

        foreach ($records as $record) {
            $byKey[$record->key()] = $record;
        }

        /** @var list<array{point: string, target: string, replacement: string, owner: string}> $provenance */
        $provenance = [];
        /** @var array<string, string> $incomingOwner */
        $incomingOwner = [];
        /** @var array<string, list<string>> $graph */
        $graph = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->replacements as $replacement) {
                $targetKey = $replacement->point."\0".$replacement->targetId;
                $replacementKey = $replacement->point."\0".$replacement->replacementId;
                $target = $byKey[$targetKey] ?? null;
                $incoming = $byKey[$replacementKey] ?? null;

                if ($target === null) {
                    throw CompilationException::replacementTargetMissing(
                        point: $replacement->point,
                        targetId: $replacement->targetId,
                        owner: $manifest->composerName,
                    );
                }

                if ($incoming === null) {
                    throw CompilationException::replacementMissing(
                        point: $replacement->point,
                        replacementId: $replacement->replacementId,
                        owner: $manifest->composerName,
                    );
                }

                if ($incoming->owner !== $manifest->composerName) {
                    throw CompilationException::replacementForeignOwner(
                        point: $replacement->point,
                        replacementId: $replacement->replacementId,
                        owner: $manifest->composerName,
                        actualOwner: $incoming->owner,
                    );
                }

                $claimed = $incomingOwner[$targetKey] ?? null;

                if ($claimed !== null) {
                    throw CompilationException::replacementDuplicateIncoming(
                        point: $replacement->point,
                        targetId: $replacement->targetId,
                        firstOwner: $claimed,
                        secondOwner: $manifest->composerName,
                    );
                }

                $incomingOwner[$targetKey] = $manifest->composerName;
                $graph[$replacementKey][] = $targetKey;
                $provenance[] = [
                    'point' => $replacement->point,
                    'target' => $replacement->targetId,
                    'replacement' => $replacement->replacementId,
                    'owner' => $manifest->composerName,
                ];
            }
        }

        $this->assertGraphAcyclic(
            graph: $graph,
            onCycle: static fn (string $node, string $cycle): CompilationException => CompilationException::replacementCycle(
                point: $byKey[$node]->point ?? 'unknown',
                path: $cycle,
            ),
        );

        $effective = array_values(array_filter(
            $records,
            static fn (NormalizedExtension $record): bool => ! isset($incomingOwner[$record->key()]),
        ));

        return [
            'effective' => $effective,
            'replacements' => $provenance,
        ];
    }

    /**
     * @param  list<NormalizedExtension>  $records
     */
    public function validateMenuOrder(array $records): void
    {
        /** @var array<string, NormalizedExtension> $menus */
        $menus = [];

        foreach ($records as $record) {
            if ($record->point === 'menu') {
                $menus[$record->id] = $record;
            }
        }

        foreach ($menus as $record) {
            if ($record->after === null) {
                continue;
            }

            $panel = explode(':', $record->id, 2)[0];
            $afterId = $panel.':'.$record->after;

            if (! isset($menus[$afterId])) {
                throw CompilationException::menuAfterMissing(id: $record->id, after: $record->after, owner: $record->owner);
            }
        }

        /** @var array<string, list<string>> $graph */
        $graph = [];

        foreach ($menus as $record) {
            if ($record->after === null) {
                continue;
            }

            $panel = explode(':', $record->id, 2)[0];
            $graph[$record->id][] = $panel.':'.$record->after;
        }

        $this->assertGraphAcyclic(
            graph: $graph,
            onCycle: static fn (string $node, string $cycle): CompilationException => CompilationException::menuCycle($cycle),
        );
    }

    /**
     * @param  array<string, list<string>>  $graph
     * @param  callable(string, string): CompilationException  $onCycle
     */
    private function assertGraphAcyclic(array $graph, callable $onCycle): void
    {
        /** @var array<string, true> $visited */
        $visited = [];
        /** @var array<string, true> $visiting */
        $visiting = [];

        foreach (array_keys($graph) as $node) {
            $this->visitGraphNode($node, $visiting, $graph, $visited, $onCycle);
        }
    }

    /**
     * @param  array<string, true>  $visiting
     * @param  array<string, list<string>>  $graph
     * @param  array<string, true>  $visited
     * @param  callable(string, string): CompilationException  $onCycle
     */
    private function visitGraphNode(string $node, array &$visiting, array $graph, array &$visited, callable $onCycle): void
    {
        if (isset($visiting[$node])) {
            throw $onCycle($node, implode(' -> ', [...array_keys($visiting), $node]));
        }

        if (isset($visited[$node])) {
            return;
        }

        $visiting[$node] = true;

        foreach ($graph[$node] ?? [] as $next) {
            $this->visitGraphNode($next, $visiting, $graph, $visited, $onCycle);
        }

        unset($visiting[$node]);
        $visited[$node] = true;
    }

    private function isKnownExtender(Extender $extender): bool
    {
        return array_any(PipelineStages::ORDER, fn (string $class): bool => $extender instanceof $class);
    }
}
