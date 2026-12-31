<?php

declare(strict_types=1);

namespace Chatom\Schema;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Closure;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

/** Registers Chatom core and configured-space migration sets with Packman SchemaSets. */
#[Internal('Registered with Packman SchemaExtensions by ChatomCorePlugin.')]
final readonly class ChatomSchemaSets implements SchemaSetProvider
{
    /**
     * @param  (Closure(): ?string)|null  $spaceMigrationsResolver
     * @param  (Closure(): ?CompiledSchema)|null  $compiledSchemaResolver
     */
    public function __construct(
        private ?Closure $spaceMigrationsResolver = null,
        private ?Closure $compiledSchemaResolver = null,
    ) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        $coreDir = dirname(__DIR__, 2).'/database/migrations';
        $sets = [
            new SchemaSet(
                package: 'axiomasoft/chatom',
                name: 'core',
                scope: SchemaScope::Central,
                path: $coreDir,
                version: 1,
                drivers: ['sqlite', 'mysql', 'pgsql'],
                lifecycle: SchemaLifecycle::Platform,
            ),
        ];

        $spaceDir = $this->spaceMigrationsResolver instanceof Closure ? ($this->spaceMigrationsResolver)() : null;

        if ($spaceDir === null || $spaceDir === '') {
            return $sets;
        }

        $realCore = $this->canonicalPath($coreDir);

        if (is_dir($spaceDir) && $this->canonicalPath($spaceDir) !== $realCore) {
            $sets[] = new SchemaSet(
                package: 'axiomasoft/chatom',
                name: 'spaces',
                scope: SchemaScope::Central,
                path: $spaceDir,
                version: 1,
                drivers: ['sqlite', 'mysql', 'pgsql'],
                lifecycle: SchemaLifecycle::Platform,
                requires: ['axiomasoft/chatom'],
            );
        }

        $compiled = $this->compiledSchemaResolver instanceof Closure ? ($this->compiledSchemaResolver)() : null;

        if ($compiled !== null) {
            $defaultConnection = $compiled->space('default')?->connection;

            foreach ($compiled->spaces as $spaceId => $space) {
                if ($spaceId === 'default') {
                    continue;
                }

                $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', str_replace('_', '-', $spaceId)));
                $slug = trim($slug, '-');

                if ($slug === '') {
                    continue;
                }

                foreach ([$spaceDir.'/'.$spaceId, $spaceDir.'/'.$slug] as $candidateDir) {
                    if (! is_dir($candidateDir) || $this->canonicalPath($candidateDir) === $realCore) {
                        continue;
                    }

                    $dedicated = $space->connection !== '' && $space->connection !== $defaultConnection;
                    $sets[] = new SchemaSet(
                        package: 'axiomasoft/chatom',
                        name: 'space-'.$slug,
                        scope: $dedicated ? SchemaScope::Dedicated : SchemaScope::Central,
                        path: $candidateDir,
                        version: 1,
                        drivers: ['sqlite', 'mysql', 'pgsql'],
                        lifecycle: SchemaLifecycle::Platform,
                        requires: ['axiomasoft/chatom'],
                        connection: $dedicated ? $space->connection : null,
                    );

                    break;
                }
            }
        }

        return $sets;
    }

    private function canonicalPath(string $path): string
    {
        $real = realpath($path);

        return $real !== false ? $real : $path;
    }
}
