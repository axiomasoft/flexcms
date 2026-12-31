<?php

declare(strict_types=1);

namespace Flex\Wire\Testing;

use Flex\Wire\Client\WireTransportInterface;
use Flex\Wire\WireRequest;
use Flex\Wire\WireResponse;

final class ContractDouble implements WireTransportInterface
{
    /** @var list<array{request: WireRequest, cell: string, timeoutMs: int}> */
    public array $calls = [];

    public function __construct(private readonly DoubleServer $server, public ?FaultMode $fault = null) {}

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $this->calls[] = ['request' => $request, 'cell' => $audienceCell, 'timeoutMs' => $timeoutMs];

        return $this->server->receive($request, $this->fault);
    }
}
