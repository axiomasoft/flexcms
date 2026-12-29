<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Packman\Attributes\Internal;

#[Internal]
final readonly class NodeActionOutcome
{
    /** @param array<string, mixed> $state
     * @param  array<string, mixed>  $data
     */
    public function __construct(public array $state, public array $data, public int $version) {}
}
