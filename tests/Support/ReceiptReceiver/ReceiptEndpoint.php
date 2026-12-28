<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

final readonly class ReceiptEndpoint
{
    public function __construct(
        private Inbox $inbox,
        private Signer $signer,
        private string $allowedSource = 'i1/s1/retail',
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $faults
     * @return array{status: int, headers: array<string, string>, rawBody: string, contentType: string}
     */
    public function handle(
        string $canonicalPath,
        string $pathSource,
        string $pathEventId,
        array $headers,
        string $rawBody,
        int $nowTimestamp,
        array $faults = [],
    ): array {
        if ($pathSource !== $this->allowedSource || ! self::isUuid($pathEventId)) {
            return [
                'status' => 404,
                'headers' => [],
                'rawBody' => '<html><body>Not Found</body></html>',
                'contentType' => 'text/html; charset=utf-8',
            ];
        }

        if (($faults['getStatus'] ?? null) === 503) {
            $this->inbox->recordRequest('GET', $canonicalPath, 503, (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return [
                'status' => 503,
                'headers' => [],
                'rawBody' => json_encode(['error' => 'injected_unavailable'], JSON_THROW_ON_ERROR),
                'contentType' => 'application/json',
            ];
        }

        if (! empty($faults['unsignedHtml404'])) {
            $this->inbox->recordRequest('GET', $canonicalPath, 404, (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return [
                'status' => 404,
                'headers' => [],
                'rawBody' => '<html><body>Proxy 404 Not Found</body></html>',
                'contentType' => 'text/html; charset=utf-8',
            ];
        }

        if ($rawBody !== '') {
            $this->inbox->recordRequest('GET', $canonicalPath, 400, (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return [
                'status' => 400,
                'headers' => [],
                'rawBody' => json_encode(['error' => 'get_must_have_empty_body'], JSON_THROW_ON_ERROR),
                'contentType' => 'application/json',
            ];
        }

        $auth = $this->signer->verifyRequest('GET', $canonicalPath, $pathSource, $headers, '', $nowTimestamp);
        if (! $auth['ok']) {
            $this->inbox->recordRequest('GET', $canonicalPath, $auth['status'], (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return [
                'status' => $auth['status'],
                'headers' => [],
                'rawBody' => json_encode(['error' => $auth['error']], JSON_THROW_ON_ERROR),
                'contentType' => 'application/json',
            ];
        }

        $receipt = $this->inbox->find($pathSource, $pathEventId);
        $replyTs = $nowTimestamp + (int) ($faults['replyClockOffsetSeconds'] ?? 0);
        $respAttemptId = is_string($faults['wrongAttemptId'] ?? null) ? $faults['wrongAttemptId'] : $auth['attemptId'];

        if ($receipt === null) {
            $status = 404;
            $this->inbox->recordRequest('GET', $canonicalPath, $status, $auth['deliveryId'], $auth['attemptId']);
            $body = json_encode([
                'source' => $pathSource,
                'eventId' => $pathEventId,
                'found' => false,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $respHeaders = $this->signer->signResponseHeaders(
                $auth['keyId'],
                'GET',
                $canonicalPath,
                $status,
                $replyTs,
                $auth['deliveryId'],
                $respAttemptId,
                $body,
                $auth['replySecret'],
            );

            return [
                'status' => $status,
                'headers' => $respHeaders,
                'rawBody' => $body,
                'contentType' => 'application/json',
            ];
        }

        $status = 200;
        $this->inbox->recordRequest('GET', $canonicalPath, $status, $auth['deliveryId'], $auth['attemptId']);
        $body = json_encode([
            'source' => $receipt->source,
            'eventId' => $receipt->eventId,
            'eventSha256' => ! empty($faults['tamperEventHash']) ? str_repeat('0', 64) : $receipt->eventSha256,
            'receiptId' => $receipt->receiptId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $overrideHash = ! empty($faults['swapResponseAndEventHash']) ? $receipt->eventSha256 : null;
        $respHeaders = $this->signer->signResponseHeaders(
            $auth['keyId'],
            'GET',
            $canonicalPath,
            $status,
            $replyTs,
            $auth['deliveryId'],
            $respAttemptId,
            $body,
            $auth['replySecret'],
            $overrideHash,
        );

        if (! empty($faults['tamperResponseByte'])) {
            $body .= ' ';
        }
        if (! empty($faults['badResponseSignature'])) {
            $respHeaders['X-Signature'] = str_repeat('b', 64);
        }

        return [
            'status' => $status,
            'headers' => $respHeaders,
            'rawBody' => $body,
            'contentType' => 'application/json',
        ];
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
    }
}
