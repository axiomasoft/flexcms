<?php

declare(strict_types=1);

namespace Chatom\Attachments\Schema;

use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

/** Registers Chatom attachments migration sets with Packman SchemaSets. */
#[Internal('Registered with Packman SchemaExtensions by AttachmentsPlugin.')]
final readonly class AttachmentsSchemaSets implements SchemaSetProvider
{
    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: 'axiomasoft/chatom-attachments',
                name: 'attachments',
                scope: SchemaScope::Central,
                path: dirname(__DIR__, 2).'/database/migrations',
                version: 1,
                drivers: ['sqlite', 'mysql', 'pgsql'],
                lifecycle: SchemaLifecycle::Module,
            ),
        ];
    }
}
