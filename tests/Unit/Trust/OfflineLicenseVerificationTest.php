<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\SequenceDecision;
use FlexCMS\Trust\Verify\Data\SequenceFloor;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerificationPurpose;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\SequenceGuard;
use FlexCMS\Trust\Verify\TrustException;
use PHPUnit\Framework\TestCase;

final class OfflineLicenseVerificationTest extends TestCase
{
    public function test_verifies_ed25519_envelope_offline_and_rejects_single_byte_tampering(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($keypair));
        $secKey = sodium_crypto_sign_secretkey($keypair);

        $roots = new TrustRoots(
            version: 1,
            rootKid: 'issuer-2026-01',
            rootPublicKeyB64: $pubB64,
            trustSetDigest: str_repeat('a', 64),
            keys: [
                new TrustKey(
                    kid: 'issuer-2026-01',
                    issuer: 'flexcms',
                    format: 'entitlement.v1',
                    publicKeyB64: $pubB64,
                    role: 'entitlement',
                ),
            ],
        );

        $payloadBytes = CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'issuer' => 'flexcms',
            'kid' => 'issuer-2026-01',
            'sequence' => 7,
            'stream' => 'entitlement',
        ]);
        $payloadB64 = base64_encode($payloadBytes);
        $sigB64 = base64_encode(sodium_crypto_sign_detached("flexcms/entitlement.v1\x00".$payloadBytes, $secKey));

        $envelope = CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'kid' => 'issuer-2026-01',
            'payloadB64' => $payloadB64,
            'signatureB64' => $sigB64,
        ]);

        $verifier = new EnvelopeVerifier($roots);
        $verified = $verifier->verify($envelope, VerificationPurpose::Entitlement);
        self::assertSame('issuer-2026-01', $verified->kid);
        self::assertSame('flexcms', $verified->issuer);
        self::assertSame(7, $verified->data['sequence']);

        // Flip 1 byte in payloadB64 without re-signing -> rejected offline.
        $tamperedBytes = $payloadBytes;
        $tamperedBytes[strlen($tamperedBytes) - 2] = '8';
        $tamperedEnvelope = CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'kid' => 'issuer-2026-01',
            'payloadB64' => base64_encode($tamperedBytes),
            'signatureB64' => $sigB64,
        ]);

        $this->expectException(TrustException::class);
        $verifier->verify($tamperedEnvelope, VerificationPurpose::Entitlement);
    }

    public function test_sequence_guard_rejects_rollback_behind_floor(): void
    {
        $guard = new SequenceGuard;
        $floor = new SequenceFloor('entitlement:flexcms:inst-1', 7, str_repeat('b', 64));

        $regression = $guard->compare($floor, 'entitlement:flexcms:inst-1', 6, str_repeat('c', 64));
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $regression->status);
        self::assertFalse($regression->isAccepted());

        $replay = $guard->compare($floor, 'entitlement:flexcms:inst-1', 7, str_repeat('b', 64));
        self::assertSame(SequenceDecision::STATUS_EXACT_REPLAY, $replay->status);
        self::assertTrue($replay->isAccepted());

        $conflict = $guard->compare($floor, 'entitlement:flexcms:inst-1', 7, str_repeat('d', 64));
        self::assertSame(SequenceDecision::STATUS_CONFLICT, $conflict->status);
        self::assertFalse($conflict->isAccepted());

        $new = $guard->compare($floor, 'entitlement:flexcms:inst-1', 8, str_repeat('e', 64));
        self::assertSame(SequenceDecision::STATUS_NEW, $new->status);
        self::assertTrue($new->isAccepted());
        self::assertSame(8, $new->nextFloor->maxSequence);
    }
}
