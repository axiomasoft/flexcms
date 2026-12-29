<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

use Packman\Attributes\Internal;

/** Compiled operator configuration; endpoints may reference only its name. */
#[Internal]
final readonly class EgressProfile
{
    /**
     * @param  list<string>  $cidrs
     * @param  list<string>  $hosts
     */
    public function __construct(
        public string $name,
        public array $cidrs,
        public array $hosts,
    ) {}

    public static function public(): self
    {
        return new self('public', [], []);
    }
}
