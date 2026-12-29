<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Closure;
use LogicException;
use Override;
use Packman\Attributes\Internal;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\ParticipantFactory;

/** @internal Named ParticipantFactory backed by a lazy facility factory closure. */
#[Internal]
final readonly class ClosureParticipantFactory implements ParticipantFactory
{
    /** @param Closure(): mixed $create */
    public function __construct(private Closure $create) {}

    #[Override]
    public function create(): Facility
    {
        $facility = ($this->create)();
        if (! $facility instanceof Facility) {
            throw new LogicException;
        }

        return $facility;
    }
}
