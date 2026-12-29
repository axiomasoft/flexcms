<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class EgressProfiles
{
    /** @param array<string, EgressProfile> $profiles */
    public function __construct(public array $profiles) {}

    public function profile(?string $name): ?EgressProfile
    {
        return $name === null || $name === 'public' ? EgressProfile::public() : ($this->profiles[$name] ?? null);
    }
}
