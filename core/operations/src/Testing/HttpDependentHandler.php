<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Flex\Operations\Invocation\Contracts\RequestContextProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class HttpDependentHandler
{
    public function __construct(private RequestContextProvider $contexts) {}

    /** @return array{actor: string} */
    public function handle(): array
    {
        $resolved = $this->contexts->current();

        return ['actor' => $resolved->principal()->principalId()];
    }
}
