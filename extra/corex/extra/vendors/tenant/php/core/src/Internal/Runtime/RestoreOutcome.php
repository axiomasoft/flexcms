<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use Packman\Attributes\Internal;
use Tenant\Data\Context\ResolvedIsolation;
use Throwable;

/** @internal Result of FrameRestorer: the re-resolved previous context (if any) and every failure. */
#[Internal]
final readonly class RestoreOutcome
{
    /** @param list<Throwable> $failures */
    public function __construct(public ?ResolvedIsolation $resolved, public array $failures) {}
}
