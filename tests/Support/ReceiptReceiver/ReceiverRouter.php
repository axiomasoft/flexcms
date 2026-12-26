<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

final readonly class ReceiverRouter
{
    private EventEndpoint $eventEndpoint;

    private ReceiptEndpoint $receiptEndpoint;

    public function __construct(
        Inbox $inbox,
        Signer $signer,
        string $allowedSource = 'i1/s1/retail',
        string $allowedScopeRef = 's1',
    ) {
        $this->eventEndpoint = new EventEndpoint($inbox, $signer, $allowedSource, $allowedScopeRef);
        $this->receiptEndpoint = new ReceiptEndpoint($inbox, $signer, $allowedSource);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $faults
     * @return array{status: int, headers: array<string, string>, rawBody: string, contentType: string, dropAfterCommit?: bool}
     */
    public function dispatch(
        string $method,
        string $uri,
        array $headers,
        string $rawBody,
        int $nowTimestamp,
        array $faults = [],
    ): array {
        $method = strtoupper($method);
        $path = parse_url($uri, PHP_URL_PATH) ?: $uri;

        if ($method === 'GET' && $path === '/health') {
            return [
                'status' => 200,
                'headers' => [],
                'rawBody' => json_encode(['ok' => true, 'service' => 'flexcms-test-receiver'], JSON_THROW_ON_ERROR),
                'contentType' => 'application/json',
            ];
        }

        // Exact allowed test route: /test/v1/events/{inst}/{site}/{channel}/{eventId}
        if (preg_match('#\A(/test/v1/events/([a-z0-9_-]+/[a-z0-9_-]+/[a-z0-9_-]+)/([0-9a-f-]{36}))\z#', $path, $m) === 1) {
            if ($method === 'POST') {
                return $this->eventEndpoint->handle($m[1], $m[2], $m[3], $headers, $rawBody, $nowTimestamp, $faults);
            }
            if ($method === 'GET') {
                return $this->receiptEndpoint->handle($m[1], $m[2], $m[3], $headers, $rawBody, $nowTimestamp, $faults);
            }

            return [
                'status' => 405,
                'headers' => [],
                'rawBody' => json_encode(['error' => 'method_not_allowed'], JSON_THROW_ON_ERROR),
                'contentType' => 'application/json',
            ];
        }

        return [
            'status' => 404,
            'headers' => [],
            'rawBody' => '<html><body>Not Found</body></html>',
            'contentType' => 'text/html; charset=utf-8',
        ];
    }
}
