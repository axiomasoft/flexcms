<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

interface ExchangeTransport
{
    /**
     * Sends one stateless HTTP request without carrying cookies or session state across attempts.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws DeliveryException when transport fails or response is truncated/dropped
     */
    public function send(string $method, string $url, array $headers, string $body, int $timeoutSeconds): array;
}
