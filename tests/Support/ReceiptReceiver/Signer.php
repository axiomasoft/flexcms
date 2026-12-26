<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

/**
 * Standalone C7 section 6 HMAC-SHA256 signer/verifier for the test receiver.
 * Separate directional keys (`sendSecret` for requests, `replySecret` for responses).
 */
final readonly class Signer
{
    /**
     * @param  array<string, array{source: string, sendSecret: string, replySecret: string, testMode: bool}>  $keys
     */
    public function __construct(
        private array $keys,
        private int $clockSkewSeconds = 300,
    ) {}

    public static function signingString(
        string $keyId,
        string $method,
        string $canonicalPath,
        string $statusOrDash,
        int $timestamp,
        string $deliveryId,
        string $attemptId,
        string $bodySha256,
    ): ?string {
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
                return null;
            }
        }

        return implode("\n", $fields);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{ok: true, keyId: string, deliveryId: string, attemptId: string, timestamp: int, replySecret: string, bodySha256: string}
     *                                                                                                                                        |array{ok: false, status: int, error: string}
     */
    public function verifyRequest(
        string $method,
        string $canonicalPath,
        string $expectedSource,
        array $headers,
        string $rawBody,
        int $nowTimestamp,
    ): array {
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower($k)] = $v;
        }
        foreach (['x-key-id', 'x-timestamp', 'x-delivery-id', 'x-attempt-id', 'x-signature'] as $h) {
            if (! isset($norm[$h]) || $norm[$h] === '' || preg_match('/[\x00-\x1F\x7F]/', $norm[$h]) === 1) {
                return ['ok' => false, 'status' => 401, 'error' => 'missing_headers'];
            }
        }

        $keyId = $norm['x-key-id'];
        $entry = $this->keys[$keyId] ?? null;
        if ($entry === null || $entry['source'] !== $expectedSource || $entry['testMode'] !== true) {
            return ['ok' => false, 'status' => 403, 'error' => 'unknown_or_unbound_key'];
        }
        if (hash_equals($entry['sendSecret'], $entry['replySecret'])) {
            return ['ok' => false, 'status' => 500, 'error' => 'invalid_key_direction'];
        }

        if (preg_match('/\A\d{1,12}\z/', $norm['x-timestamp']) !== 1) {
            return ['ok' => false, 'status' => 401, 'error' => 'invalid_timestamp'];
        }
        $ts = (int) $norm['x-timestamp'];
        if (abs($nowTimestamp - $ts) > $this->clockSkewSeconds) {
            return ['ok' => false, 'status' => 401, 'error' => 'clock_skew_exceeded'];
        }

        $bodySha256 = hash('sha256', $rawBody);
        $signing = self::signingString(
            $keyId,
            $method,
            $canonicalPath,
            '-',
            $ts,
            $norm['x-delivery-id'],
            $norm['x-attempt-id'],
            $bodySha256,
        );
        if ($signing === null) {
            return ['ok' => false, 'status' => 400, 'error' => 'invalid_signing_fields'];
        }

        $expectedSig = hash_hmac('sha256', $signing, $entry['sendSecret']);
        if (! hash_equals($expectedSig, strtolower($norm['x-signature']))) {
            return ['ok' => false, 'status' => 401, 'error' => 'invalid_signature'];
        }

        return [
            'ok' => true,
            'keyId' => $keyId,
            'deliveryId' => $norm['x-delivery-id'],
            'attemptId' => $norm['x-attempt-id'],
            'timestamp' => $ts,
            'replySecret' => $entry['replySecret'],
            'bodySha256' => $bodySha256,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function signResponseHeaders(
        string $keyId,
        string $method,
        string $canonicalPath,
        int $status,
        int $timestamp,
        string $deliveryId,
        string $attemptId,
        string $rawResponseBody,
        string $replySecret,
        ?string $overrideBodyHashForFaultTest = null,
    ): array {
        $hash = $overrideBodyHashForFaultTest ?? hash('sha256', $rawResponseBody);
        $signing = self::signingString(
            $keyId,
            $method,
            $canonicalPath,
            (string) $status,
            $timestamp,
            $deliveryId,
            $attemptId,
            $hash,
        );
        $sig = hash_hmac('sha256', (string) $signing, $replySecret);

        return [
            'X-Key-Id' => $keyId,
            'X-Timestamp' => (string) $timestamp,
            'X-Delivery-Id' => $deliveryId,
            'X-Attempt-Id' => $attemptId,
            'X-Signature' => $sig,
        ];
    }
}
