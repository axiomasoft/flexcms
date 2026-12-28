<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class EventEndpoint
{
    /** @var list<string> */
    private const array ALLOWED_FIELDS = ['source', 'eventId', 'type', 'version', 'testMode', 'scopeRef', 'orderId'];

    public function __construct(
        private Inbox $inbox,
        private Signer $signer,
        private string $allowedSource = 'i1/s1/retail',
        private string $allowedScopeRef = 's1',
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $faults
     * @return array{status: int, headers: array<string, string>, rawBody: string, contentType: string, dropAfterCommit?: bool}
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
            return $this->unsignedError(404, 'unknown_target');
        }

        if (($faults['postStatus'] ?? null) === 503) {
            $this->inbox->recordRequest('POST', $canonicalPath, 503, (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return $this->unsignedError(503, 'injected_unavailable');
        }

        $auth = $this->signer->verifyRequest('POST', $canonicalPath, $pathSource, $headers, $rawBody, $nowTimestamp);
        if (! $auth['ok']) {
            $this->inbox->recordRequest('POST', $canonicalPath, $auth['status'], (string) ($headers['x-delivery-id'] ?? ''), (string) ($headers['x-attempt-id'] ?? ''));

            return $this->unsignedError($auth['status'], $auth['error']);
        }

        try {
            $decoded = CanonicalJson::decodeStrictWithShape($rawBody, 8192, 4);
        } catch (TrustException) {
            $this->inbox->recordRequest('POST', $canonicalPath, 422, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(422, 'invalid_json');
        }

        if (($decoded['types'][''] ?? null) !== 'object' || ! is_array($decoded['value'])) {
            $this->inbox->recordRequest('POST', $canonicalPath, 422, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(422, 'invalid_json_object');
        }

        $body = $decoded['value'];
        if (array_keys($body) !== self::ALLOWED_FIELDS) {
            $this->inbox->recordRequest('POST', $canonicalPath, 422, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(422, 'disallowed_or_disordered_fields');
        }

        if ($body['testMode'] !== true) {
            $this->inbox->recordRequest('POST', $canonicalPath, 403, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(403, 'test_mode_required');
        }

        if ($body['source'] !== $pathSource
            || $body['eventId'] !== $pathEventId
            || $body['type'] !== 'sales.order_placed'
            || $body['version'] !== 1
            || $body['scopeRef'] !== $this->allowedScopeRef
            || ! is_string($body['orderId'])
            || ! self::isUuid($body['orderId'])) {
            $this->inbox->recordRequest('POST', $canonicalPath, 422, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(422, 'invalid_event_fields');
        }

        $expectedCanonical = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($rawBody !== $expectedCanonical) {
            $this->inbox->recordRequest('POST', $canonicalPath, 422, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(422, 'non_canonical_bytes');
        }

        $verified = new VerifiedEvent(
            source: $pathSource,
            eventId: $pathEventId,
            type: 'sales.order_placed',
            version: 1,
            testMode: true,
            scopeRef: $this->allowedScopeRef,
            orderId: $body['orderId'],
            rawBody: $rawBody,
            eventSha256: $auth['bodySha256'],
            deliveryId: $auth['deliveryId'],
            attemptId: $auth['attemptId'],
        );

        $faultBeforeEffect = ! empty($faults['faultBeforeEffect'])
            ? static function (): void {
                throw new \RuntimeException('injected_fault_before_effect');
            }
        : null;

        try {
            $receipt = $this->inbox->accept($verified, $faultBeforeEffect);
        } catch (ReceiverConflictException $e) {
            $this->inbox->recordRequest('POST', $canonicalPath, 409, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(409, $e->errorCode);
        } catch (\RuntimeException $e) {
            $this->inbox->recordRequest('POST', $canonicalPath, 500, $auth['deliveryId'], $auth['attemptId']);

            return $this->unsignedError(500, 'inbox_transaction_aborted');
        }

        $status = $receipt->created ? 201 : 200;
        $this->inbox->recordRequest('POST', $canonicalPath, $status, $auth['deliveryId'], $auth['attemptId']);

        $dropAfterCommit = ! empty($faults['dropAfterCommit']);
        if ($dropAfterCommit) {
            return [
                'status' => $status,
                'headers' => [],
                'rawBody' => '',
                'contentType' => 'application/json',
                'dropAfterCommit' => true,
            ];
        }

        $respPayload = [
            'source' => $receipt->source,
            'eventId' => $receipt->eventId,
            'eventSha256' => ! empty($faults['tamperEventHash']) ? str_repeat('0', 64) : $receipt->eventSha256,
            'receiptId' => $receipt->receiptId,
        ];
        $respBody = json_encode($respPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $respAttemptId = is_string($faults['wrongAttemptId'] ?? null) ? $faults['wrongAttemptId'] : $auth['attemptId'];
        $overrideHash = ! empty($faults['swapResponseAndEventHash']) ? $receipt->eventSha256 : null;
        $replyTs = $nowTimestamp + (int) ($faults['replyClockOffsetSeconds'] ?? 0);

        $respHeaders = $this->signer->signResponseHeaders(
            $auth['keyId'],
            'POST',
            $canonicalPath,
            $status,
            $replyTs,
            $auth['deliveryId'],
            $respAttemptId,
            $respBody,
            $auth['replySecret'],
            $overrideHash,
        );

        if (! empty($faults['tamperResponseByte'])) {
            $respBody .= ' ';
        }
        if (! empty($faults['badResponseSignature'])) {
            $respHeaders['X-Signature'] = str_repeat('a', 64);
        }

        return [
            'status' => $status,
            'headers' => $respHeaders,
            'rawBody' => $respBody,
            'contentType' => 'application/json',
        ];
    }

    /** @return array{status: int, headers: array<string, string>, rawBody: string, contentType: string} */
    private function unsignedError(int $status, string $error): array
    {
        return [
            'status' => $status,
            'headers' => [],
            'rawBody' => json_encode(['error' => $error], JSON_THROW_ON_ERROR),
            'contentType' => 'application/json',
        ];
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
    }
}
