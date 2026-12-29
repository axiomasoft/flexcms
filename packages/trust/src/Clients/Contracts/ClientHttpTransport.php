<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients\Contracts;

interface ClientHttpTransport
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeoutSeconds = 15,
        int $maxBytes = 2_097_152,
    ): array;
}
