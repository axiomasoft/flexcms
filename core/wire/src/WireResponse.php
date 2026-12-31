<?php

declare(strict_types=1);

namespace Flex\Wire;

final readonly class WireResponse
{
    /** @param array<string, string|list<string>> $headers */
    public function __construct(public int $status, public array $headers, public string $body) {}
}
