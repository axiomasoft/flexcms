<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Spaces\ChatSpaceProvider;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SpaceProviders
{
    /**
     * @param  list<class-string<ChatSpaceProvider>>  $providers
     */
    public function __construct(
        public string $default,
        public array $providers,
    ) {}

}
