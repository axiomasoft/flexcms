<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema;

use Chatom\Poll\Internal\Schema\Steps\V1;
use Chatom\Schema\Contracts\RetiresSteps;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Packman\Attributes\Internal;

/** Poll node state of every space; each space keeps its own rows with a real foreign key to its messages. */
#[Internal]
final class PollSchemaComponent implements RetiresSteps, SchemaComponent
{
    public function id(): string
    {
        return 'poll';
    }

    public function tables(): array
    {
        return ['polls', 'poll_votes'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000301_create_polls' => V1\CreatePolls::class,
            '2026_10_01_000302_create_poll_votes' => V1\CreatePollVotes::class,
        ];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->feature('extension_child_storage');
    }

    /** Pre-release step ids folded or renamed at the 1.0 schema freeze. */
    public function retiredSteps(): array
    {
        return ['2026_10_01_000301_create_poll_extensions' => 'renamed to 2026_10_01_000301_create_polls'];
    }
}
