<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Testing;

use Closure;
use FlexCMS\Wire\Client\WireTransportException;
use FlexCMS\Wire\Server\CommandInProgressException;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResponse;
use FlexCMS\Wire\WireResult;

final readonly class DoubleServer
{
    /** @param (Closure(WireCall): WireResult)|null $handler */
    public function __construct(
        private WireProtocol $protocol,
        private WireOperation $operation,
        private ?Closure $handler = null,
    ) {}

    public function receive(WireRequest $request, ?FaultMode $fault = null): WireResponse
    {
        if ($fault === FaultMode::Timeout) {
            throw WireTransportException::timeout();
        }

        try {
            $call = $this->protocol->verifyRequest($request, $this->operation);
        } catch (WireError $error) {
            return $this->protocol->badRequest($error);
        }

        $result = match ($fault) {
            FaultMode::CommandInProgress => $this->protocol->failure(new CommandInProgressException, $call->traceparent),
            FaultMode::Unavailable => $this->protocol->failure(WireTransportException::unavailable(), $call->traceparent),
            FaultMode::EpochDrift => $this->protocol->failure(
                new WireError('wire.policy_epoch_changed', 409, 'Authorization changed while preparing the command.', true),
                $call->traceparent,
            ),
            FaultMode::Replay => WireResult::applied($call->payload())->asReplay(),
            default => $this->handler === null ? WireResult::applied($call->payload()) : ($this->handler)($call),
        };

        $response = $this->protocol->response($call, $result);
        if ($fault === FaultMode::InvalidSignature) {
            return new WireResponse($response->status, $response->headers, str_replace(';sig=', ';sig=0', $response->body));
        }

        return $response;
    }
}
