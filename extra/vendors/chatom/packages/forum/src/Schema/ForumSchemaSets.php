<?php

declare(strict_types=1);

namespace Chatom\Forum\Schema;

use Closure;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

/** Registers Chatom forum migration sets with Packman SchemaSets. */
#[Internal('Registered with Packman SchemaExtensions by ForumPlugin.')]
final readonly class ForumSchemaSets implements SchemaSetProvider
{
    /** @param (Closure(): ?string)|null $connectionResolver */
    public function __construct(private ?Closure $connectionResolver = null) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        $configured = $this->connectionResolver instanceof Closure ? ($this->connectionResolver)() : null;
        $connection = $configured !== null && $configured !== '' ? $configured : null;

        return [
            new SchemaSet(
                package: 'axiomasoft/chatom-forum',
                name: 'forum',
                scope: $connection !== null ? SchemaScope::Dedicated : SchemaScope::Central,
                path: dirname(__DIR__, 2).'/database/migrations',
                version: 1,
                drivers: ['sqlite', 'mysql', 'pgsql'],
                lifecycle: SchemaLifecycle::Module,
                connection: $connection,
            ),
        ];
    }
}
