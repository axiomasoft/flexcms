<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;
use FlexStore\Storefront\Data\DeliveryAttempt;
use FlexStore\Storefront\Data\ReceiptLookup;
use FlexStore\Storefront\Data\ReceiverReceipt;
use Illuminate\Support\Str;

/**
 * C7 section 6 signed delivery protocol (HMAC-SHA256 with distinct directional keys).
 *
 * Signing string (9 fields separated by LF, no trailing LF):
 *   v1\n{keyId}\n{METHOD}\n{canonicalPath}\n{statusOrDash}\n{timestamp}\n{deliveryId}\n{attemptId}\n{bodySha256}
 */
final readonly class SignedExchange
{
    public function __construct(private ExchangeTransport $transport) {}

    public static function signingString(
        string $keyId,
        string $method,
        string $canonicalPath,
        string $statusOrDash,
        int $timestamp,
        string $deliveryId,
        string $attemptId,
        string $bodySha256,
    ): string {
        $fields = [
            'v1',
            $keyId,
            strtoupper($method),
            $canonicalPath,
            $statusOrDash,
            (string) $timestamp,
            $deliveryId,
            $attemptId,
            strtolower($bodySha256),
        ];
        foreach ($fields as $field) {
            if ($field === '' || preg_match('/[\x00-\x1F\x7F]/', $field) === 1) {
                throw DeliveryException::permanent('invalid_response_headers');
            }
        }

        return implode("\n", $fields);
    }

    public static function sign(string $signingString, string $secret): string
    {
        return hash_hmac('sha256', $signingString, $secret);
    }

    public function lookup(DeliveryAttempt $attempt): ReceiptLookup
    {
        $cfg = $this->validatedConfig($attempt);
        $ts = $attempt->now->getTimestamp();
        $emptyHash = hash('sha256', '');
        $sig = self::sign(
            self::signingString($cfg['keyId'], 'GET', $attempt->canonicalPath, '-', $ts, $attempt->deliveryId, $attempt->attemptId, $emptyHash),
            $cfg['sendSecret'],
        );

        try {
            $resp = $this->transport->send('GET', $cfg['baseUrl'].$attempt->canonicalPath, [
                'Accept' => 'application/json',
                'X-Key-Id' => $cfg['keyId'],
                'X-Timestamp' => (string) $ts,
                'X-Delivery-Id' => $attempt->deliveryId,
                'X-Attempt-Id' => $attempt->attemptId,
                'X-Signature' => $sig,
            ], '', $cfg['timeout']);
        } catch (DeliveryException) {
            throw DeliveryException::transient('lookup_unavailable');
        }

        $status = $resp['status'];
        if ($status >= 500) {
            throw DeliveryException::transient('lookup_unavailable', $status);
        }

        $headers = $this->normalizeHeaders($resp['headers']);
        if ($status === 404 && ! isset($headers['x-signature'])) {
            // Unsigned HTML/proxy 404 proves nothing; treat as unknown so no duplicate POST is issued.
            throw DeliveryException::transient('lookup_unavailable', 404);
        }

        if ($status !== 200 && $status !== 404) {
            throw DeliveryException::permanent('receiver_rejected', $status);
        }

        $verifiedTs = $this->verifyResponseSignature($attempt, 'GET', $status, $headers, $resp['body'], $cfg);
        $data = $this->decodeJsonObject($resp['body'], $status);

        if ($status === 404) {
            if (($data['source'] ?? null) !== $attempt->source
                || ($data['eventId'] ?? null) !== $attempt->eventId
                || ($data['found'] ?? null) !== false) {
                throw DeliveryException::permanent('receipt_mismatch', 404);
            }

            return new ReceiptLookup(false, null, 404, $attempt->deliveryId, $attempt->attemptId, $verifiedTs);
        }

        $receipt = $this->extractReceipt($attempt, $data, $status, $verifiedTs);

        return new ReceiptLookup(true, $receipt, $status, $attempt->deliveryId, $attempt->attemptId, $verifiedTs);
    }

    public function post(DeliveryAttempt $attempt): ReceiverReceipt
    {
        $cfg = $this->validatedConfig($attempt);
        $ts = $attempt->now->getTimestamp();
        $bodyHash = hash('sha256', $attempt->rawBody);
        if (! hash_equals($attempt->eventSha256, $bodyHash)) {
            throw DeliveryException::permanent('hash_mismatch');
        }

        $sig = self::sign(
            self::signingString($cfg['keyId'], 'POST', $attempt->canonicalPath, '-', $ts, $attempt->deliveryId, $attempt->attemptId, $bodyHash),
            $cfg['sendSecret'],
        );

        $resp = $this->transport->send('POST', $cfg['baseUrl'].$attempt->canonicalPath, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Key-Id' => $cfg['keyId'],
            'X-Timestamp' => (string) $ts,
            'X-Delivery-Id' => $attempt->deliveryId,
            'X-Attempt-Id' => $attempt->attemptId,
            'X-Signature' => $sig,
        ], $attempt->rawBody, $cfg['timeout']);

        $status = $resp['status'];
        if ($status >= 500) {
            throw DeliveryException::transient('receiver_unavailable', $status);
        }
        if ($status === 409) {
            throw DeliveryException::permanent('receiver_conflict', 409);
        }
        if ($status !== 200 && $status !== 201) {
            throw DeliveryException::permanent('receiver_rejected', $status);
        }

        $headers = $this->normalizeHeaders($resp['headers']);
        $verifiedTs = $this->verifyResponseSignature($attempt, 'POST', $status, $headers, $resp['body'], $cfg);
        $data = $this->decodeJsonObject($resp['body'], $status);

        return $this->extractReceipt($attempt, $data, $status, $verifiedTs);
    }

    /**
     * Verifies a captured/delayed signed response against an expected attempt, method, and current clock/epoch.
     *
     * @param  array<string, string>  $rawHeaders
     */
    public function verifyCapturedResponse(
        DeliveryAttempt $attempt,
        string $method,
        int $status,
        array $rawHeaders,
        string $rawBody,
        DateTimeImmutable $now,
        string $currentRestoreEpoch,
    ): ReceiverReceipt {
        $cfg = $this->validatedConfig($attempt);
        $headers = $this->normalizeHeaders($rawHeaders);
        $verifiedTs = $this->verifyResponseSignature($attempt, $method, $status, $headers, $rawBody, $cfg, $now);
        if (! hash_equals($currentRestoreEpoch, $attempt->restoreEpoch)) {
            throw DeliveryException::permanent('stale_epoch_response', $status);
        }
        $data = $this->decodeJsonObject($rawBody, $status);

        return $this->extractReceipt($attempt, $data, $status, $verifiedTs);
    }

    /**
     * @return array{baseUrl: string, keyId: string, sendSecret: string, replySecret: string, timeout: int, skew: int}
     */
    private function validatedConfig(DeliveryAttempt $attempt): array
    {
        $requireSandbox = (bool) config('storefront.sandbox_mode', true);
        if ($requireSandbox && (config('storefront.testMode') !== true || config('storefront.receiver.testMode') !== true)) {
            throw DeliveryException::permanent('test_mode_mismatch');
        }
        $baseUrl = rtrim((string) config('storefront.receiver.baseUrl', ''), '/');
        $parsed = parse_url($baseUrl);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)
            || ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw DeliveryException::permanent('invalid_receiver_target');
        }
        if (preg_match('#\A/test/v1/events/[a-z0-9_-]+/[a-z0-9_-]+/[a-z0-9_-]+/[0-9a-f-]{36}\z#', $attempt->canonicalPath) !== 1) {
            throw DeliveryException::permanent('invalid_receiver_target');
        }
        $keyId = (string) config('storefront.receiver.keyId', '');
        $sendSecret = (string) config('storefront.receiver.sendSecret', '');
        $replySecret = (string) config('storefront.receiver.replySecret', '');
        if ($keyId === '' || $sendSecret === '' || $replySecret === '' || hash_equals($sendSecret, $replySecret)) {
            throw DeliveryException::permanent('invalid_receiver_target');
        }

        return [
            'baseUrl' => $baseUrl,
            'keyId' => $keyId,
            'sendSecret' => $sendSecret,
            'replySecret' => $replySecret,
            'timeout' => max(1, (int) config('storefront.receiver.timeoutSeconds', 5)),
            'skew' => max(1, (int) config('storefront.receiver.clockSkewSeconds', 300)),
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array{baseUrl: string, keyId: string, sendSecret: string, replySecret: string, timeout: int, skew: int}  $cfg
     */
    private function verifyResponseSignature(
        DeliveryAttempt $attempt,
        string $method,
        int $status,
        array $headers,
        string $rawBody,
        array $cfg,
        ?DateTimeImmutable $clockNow = null,
    ): int {
        foreach (['x-key-id', 'x-timestamp', 'x-delivery-id', 'x-attempt-id', 'x-signature'] as $name) {
            if (! isset($headers[$name]) || $headers[$name] === '' || preg_match('/[\x00-\x1F\x7F]/', $headers[$name]) === 1) {
                throw DeliveryException::permanent('invalid_response_headers', $status);
            }
        }

        if (! hash_equals($cfg['keyId'], $headers['x-key-id'])) {
            throw DeliveryException::permanent('invalid_signature', $status);
        }
        if (! hash_equals($attempt->deliveryId, $headers['x-delivery-id'])) {
            throw DeliveryException::permanent('delivery_mismatch', $status);
        }
        if (! hash_equals($attempt->attemptId, $headers['x-attempt-id'])) {
            throw DeliveryException::permanent('attempt_mismatch', $status);
        }
        if (preg_match('/\A\d{1,12}\z/', $headers['x-timestamp']) !== 1) {
            throw DeliveryException::permanent('invalid_response_headers', $status);
        }
        $ts = (int) $headers['x-timestamp'];
        $refNow = ($clockNow ?? $attempt->now)->getTimestamp();
        if (abs($refNow - $ts) > $cfg['skew']) {
            throw DeliveryException::permanent('clock_skew_exceeded', $status);
        }

        $respBodySha256 = hash('sha256', $rawBody);
        $expected = self::sign(
            self::signingString(
                $cfg['keyId'],
                $method,
                $attempt->canonicalPath,
                (string) $status,
                $ts,
                $attempt->deliveryId,
                $attempt->attemptId,
                $respBodySha256,
            ),
            $cfg['replySecret'],
        );

        if (! hash_equals($expected, strtolower($headers['x-signature']))) {
            throw DeliveryException::permanent('invalid_signature', $status);
        }

        return $ts;
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(string $rawBody, int $status): array
    {
        try {
            $decoded = CanonicalJson::decodeStrictWithShape($rawBody, 8192, 6);
        } catch (TrustException) {
            throw DeliveryException::permanent('receipt_mismatch', $status);
        }
        if (($decoded['types'][''] ?? null) !== 'object' || ! is_array($decoded['value'])) {
            throw DeliveryException::permanent('receipt_mismatch', $status);
        }

        return $decoded['value'];
    }

    /** @param array<string, mixed> $data */
    private function extractReceipt(DeliveryAttempt $attempt, array $data, int $status, int $verifiedTs): ReceiverReceipt
    {
        $source = $data['source'] ?? null;
        $eventId = $data['eventId'] ?? null;
        $eventSha256 = $data['eventSha256'] ?? null;
        $receiptId = $data['receiptId'] ?? null;

        if (! is_string($source) || ! is_string($eventId) || ! is_string($eventSha256) || ! is_string($receiptId)) {
            throw DeliveryException::permanent('receipt_mismatch', $status);
        }
        if ($source !== $attempt->source || $eventId !== $attempt->eventId || ! Str::isUuid($receiptId)) {
            throw DeliveryException::permanent('receipt_mismatch', $status);
        }
        if (! hash_equals($attempt->eventSha256, strtolower($eventSha256))) {
            throw DeliveryException::permanent('hash_mismatch', $status);
        }

        return new ReceiverReceipt(
            source: $source,
            eventId: $eventId,
            eventSha256: strtolower($eventSha256),
            receiptId: $receiptId,
            httpStatus: $status,
            deliveryId: $attempt->deliveryId,
            attemptId: $attempt->attemptId,
            timestamp: $verifiedTs,
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[strtolower($k)] = $v;
        }

        return $out;
    }
}
