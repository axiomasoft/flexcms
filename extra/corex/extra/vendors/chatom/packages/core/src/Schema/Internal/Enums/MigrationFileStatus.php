<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Enums;

use Packman\Attributes\Internal;

/** Outcome of chatom:schema:sync for one migration file. The values are the --json report vocabulary. */
#[Internal]
enum MigrationFileStatus: string
{
    /** The file exists with exactly the generated content. */
    case Present = 'present';

    /** The file was missing and has been written. */
    case Written = 'written';

    /** The file is missing; --check reports it instead of writing it. */
    case WouldWrite = 'would-write';

    /** The file exists with other content and was left unchanged. */
    case Conflict = 'conflict';
}
