<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Client;

use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResponse;

interface WireTransportInterface
{
    /** @throws WireTransportException */
    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse;
}
