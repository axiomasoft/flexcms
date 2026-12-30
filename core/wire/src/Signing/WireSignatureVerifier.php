<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use FlexCMS\Wire\WireError;
use Throwable;

final readonly class WireSignatureVerifier
{
    public const int MAX_SKEW_MS = 30_000;

    public const int NONCE_TTL_MS = self::MAX_SKEW_MS * 2 + 5_000;

    public function __construct(private KeyRingInterface $keys) {}

    public static function hasValidSyntax(string $signature): bool
    {
        return preg_match('/\Av1;kid=('.WireKey::ID.');sig=([0-9a-f]{64})\z/', $signature) === 1;
    }

    public function verify(string $issuerCell, string $signature, string $signingString): void
    {
        if (preg_match('/\Av1;kid=('.WireKey::ID.');sig=([0-9a-f]{64})\z/', $signature, $matches) !== 1) {
            throw self::invalid();
        }
        $key = $this->keys->verificationKey($issuerCell, $matches[1]);
        if ($key === null || $key->id !== $matches[1] || ! hash_equals($key->mac($signingString), $matches[2])) {
            throw self::invalid();
        }
    }

    public function verifyContext(
        WireContext $context,
        string $localCell,
        int $unixMs,
        ?NonceReplayStoreInterface $nonceStore = null,
        bool $enforceNonceReplay = false,
    ): void {
        if ($context->audienceCell !== $localCell) {
            throw new WireError('invalid_audience', 403, 'Wire context is addressed to another cell.');
        }
        if (abs($unixMs - $context->issuedAtUnixMs) > self::MAX_SKEW_MS) {
            throw new WireError('stale_context', 401, 'Wire context timestamp is outside the allowed clock skew.', retryable: false);
        }
        if ($enforceNonceReplay) {
            if ($nonceStore === null) {
                throw new WireError('replay_guard_unavailable', 503, 'Wire read replay protection store is not configured.', retryable: true);
            }
            try {
                $namespace = $localCell.':'.$context->issuerCell;
                $fresh = $nonceStore->claimOnce($namespace, $context->nonce, self::NONCE_TTL_MS);
            } catch (Throwable) {
                throw new WireError('replay_guard_unavailable', 503, 'Wire nonce replay store is unavailable.', retryable: true);
            }
            if (! $fresh) {
                throw new WireError('replay_detected', 409, 'Wire request nonce has already been consumed.', retryable: false);
            }
        }
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_signature', 401, 'Invalid or missing Wire signature.');
    }
}
