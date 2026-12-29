<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use LogicException;
use Packman\Attributes\Internal;

/**
 * All compiled operation pipelines; a promoted field of RuntimeDefinitions, so it is built once at boot
 * or read back from the chatom:optimize cache.
 */
#[Internal]
final readonly class CompiledPipelines
{
    /** @param  array<string, CompiledPipeline>  $pipelines  keyed by operation id, sorted */
    public function __construct(public array $pipelines) {}

    public function get(string $operation): CompiledPipeline
    {
        return $this->pipelines[$operation]
            ?? throw new LogicException("Operation [{$operation}] has no compiled pipeline.");
    }

    /** @return list<string> */
    public function describe(): array
    {
        $lines = [];

        foreach ($this->pipelines as $pipeline) {
            array_push($lines, ...$pipeline->describe());
        }

        return $lines;
    }
}
