<?php

declare(strict_types=1);

namespace Flex\Wire\Client;

use Flex\Wire\WireRequest;
use Flex\Wire\WireResponse;

interface WireTransportInterface
{
    /** @throws WireTransportException */
    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse;
}
