<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedPayload;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EnvelopeVerifier::class)]
final class EnvelopeVerifierTest extends TestCase
{
    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $releaseKp = null;

    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $entitlementKp = null;

    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $blockDataKp = null;

    private ?EnvelopeVerifier $verifier = null;

    protected function setUp(): void
    {
        $this->releaseKp = $this->generateKeypair();
        $this->entitlementKp = $this->generateKeypair();
        $this->blockDataKp = $this->generateKeypair();
        $rootKp = $this->generateKeypair();

        $roots = new TrustRoots(
            version: 1,
            rootKid: 'root-1',
            rootPublicKeyB64: base64_encode($rootKp['public']),
            trustSetDigest: hash('sha256', 'test-trust-set'),
            keys: [
                new TrustKey('rel-1', 'flexcms-publisher', 'release.v1', base64_encode($this->releaseKp()['public']), 'release'),
                new TrustKey('ent-1', 'flexcms-issuer', 'entitlement.v1', base64_encode($this->entitlementKp()['public']), 'entitlement'),
                new TrustKey('blk-1', 'vendor-acme', 'block-data.v1', base64_encode($this->blockDataKp()['public']), 'block_data'),
            ],
            testOnly: true,
        );

        $this->verifier = new EnvelopeVerifier($roots);
    }

    public function test_verifies_valid_release_envelope(): void
    {
        $payload = ['format' => 'release.v1', 'kid' => 'rel-1', 'issuer' => 'flexcms-publisher', 'releaseId' => 'r1'];
        $envelope = $this->signEnvelope('release.v1', 'rel-1', $payload, $this->releaseKp()['secret']);

        $verified = $this->verifier()->verify($envelope, VerificationPurpose::Release);

        self::assertSame('release.v1', $verified->format);
        self::assertSame('rel-1', $verified->kid);
        self::assertSame('flexcms-publisher', $verified->issuer);
        self::assertSame('release', $verified->role);
        self::assertSame('r1', $verified->data['releaseId']);
        self::assertSame(hash('sha256', $envelope), $verified->envelopeDigest);
    }

    public function test_verifies_block_data_envelope_using_publisher_field(): void
    {
        $payload = ['format' => 'block-data.v1', 'kid' => 'blk-1', 'publisher' => 'vendor-acme', 'value' => 42];
        $envelope = $this->signEnvelope('block-data.v1', 'blk-1', $payload, $this->blockDataKp()['secret']);

        $verified = $this->verifier()->verify($envelope, VerificationPurpose::BlockData);

        self::assertSame('vendor-acme', $verified->issuer);
        self::assertSame('block_data', $verified->role);
    }

    public function test_rejects_tampered_payload_or_wrong_signature(): void
    {
        $payload = ['format' => 'release.v1', 'kid' => 'rel-1', 'issuer' => 'flexcms-publisher', 'seq' => 1];
        $raw = CanonicalJson::encode($payload);
        $sig = sodium_crypto_sign_detached('flexcms/release.v1'."\x00".$raw, $this->releaseKp()['secret']);

        $tampered = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-1',
            'payloadB64' => base64_encode(CanonicalJson::encode(array_merge($payload, ['seq' => 2]))),
            'signatureB64' => base64_encode($sig),
        ]);

        $this->assertThrowsCode('invalid_signature', fn (): VerifiedPayload => $this->verifier()->verify($tampered, VerificationPurpose::Release));
    }

    public function test_rejects_signature_without_domain_separation_prefix(): void
    {
        $payload = ['format' => 'release.v1', 'kid' => 'rel-1', 'issuer' => 'flexcms-publisher'];
        $raw = CanonicalJson::encode($payload);
        $badSig = sodium_crypto_sign_detached($raw, $this->releaseKp()['secret']);

        $envelope = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-1',
            'payloadB64' => base64_encode($raw),
            'signatureB64' => base64_encode($badSig),
        ]);

        $this->assertThrowsCode('invalid_signature', fn (): VerifiedPayload => $this->verifier()->verify($envelope, VerificationPurpose::Release));
    }

    public function test_rejects_unknown_field_missing_field_and_non_object_envelope(): void
    {
        $this->assertThrowsCode('invalid_envelope', fn (): VerifiedPayload => $this->verifier()->verify('[]', VerificationPurpose::Release));
        $this->assertThrowsCode('unknown_envelope_field', fn (): VerifiedPayload => $this->verifier()->verify(
            CanonicalJson::encode(['format' => 'release.v1', 'kid' => 'rel-1', 'payloadB64' => 'e30=', 'signatureB64' => 'e30=', 'extra' => 'x']),
            VerificationPurpose::Release,
        ));
        $this->assertThrowsCode('missing_envelope_field', fn (): VerifiedPayload => $this->verifier()->verify(
            CanonicalJson::encode(['format' => 'release.v1', 'kid' => 'rel-1', 'payloadB64' => 'e30=']),
            VerificationPurpose::Release,
        ));
    }

    public function test_rejects_format_kid_role_and_length_mismatches(): void
    {
        $entEnvelope = $this->signEnvelope(
            'entitlement.v1',
            'ent-1',
            ['format' => 'entitlement.v1', 'kid' => 'ent-1', 'issuer' => 'flexcms-issuer'],
            $this->entitlementKp()['secret'],
        );
        $this->assertThrowsCode('format_mismatch', fn (): VerifiedPayload => $this->verifier()->verify($entEnvelope, VerificationPurpose::Release));

        $unknownKid = $this->signEnvelope(
            'release.v1',
            'unknown-kid',
            ['format' => 'release.v1', 'kid' => 'unknown-kid', 'issuer' => 'flexcms-publisher'],
            $this->releaseKp()['secret'],
        );
        $this->assertThrowsCode('unknown_kid', fn (): VerifiedPayload => $this->verifier()->verify($unknownKid, VerificationPurpose::Release));

        $roleMismatch = $this->signEnvelope(
            'release.v1',
            'rel-1',
            ['format' => 'release.v1', 'kid' => 'rel-1', 'issuer' => 'flexcms-publisher'],
            $this->releaseKp()['secret'],
        );
        $this->assertThrowsCode('key_role_mismatch', fn (): VerifiedPayload => $this->verifier()->verify($roleMismatch, VerificationPurpose::StudioRelease));

        $shortSig = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-1',
            'payloadB64' => base64_encode('{}'),
            'signatureB64' => base64_encode('short'),
        ]);
        $this->assertThrowsCode('invalid_signature_length', fn (): VerifiedPayload => $this->verifier()->verify($shortSig, VerificationPurpose::Release));
    }

    public function test_rejects_inner_format_kid_and_issuer_mismatches(): void
    {
        $wrongInnerFormat = $this->signEnvelope(
            'release.v1',
            'rel-1',
            ['format' => 'entitlement.v1', 'kid' => 'rel-1', 'issuer' => 'flexcms-publisher'],
            $this->releaseKp()['secret'],
        );
        $this->assertThrowsCode('inner_format_mismatch', fn (): VerifiedPayload => $this->verifier()->verify($wrongInnerFormat, VerificationPurpose::Release));

        $wrongInnerKid = $this->signEnvelope(
            'release.v1',
            'rel-1',
            ['format' => 'release.v1', 'kid' => 'other-kid', 'issuer' => 'flexcms-publisher'],
            $this->releaseKp()['secret'],
        );
        $this->assertThrowsCode('inner_kid_mismatch', fn (): VerifiedPayload => $this->verifier()->verify($wrongInnerKid, VerificationPurpose::Release));

        $wrongInnerIssuer = $this->signEnvelope(
            'release.v1',
            'rel-1',
            ['format' => 'release.v1', 'kid' => 'rel-1', 'issuer' => 'evil-issuer'],
            $this->releaseKp()['secret'],
        );
        $this->assertThrowsCode('inner_issuer_mismatch', fn (): VerifiedPayload => $this->verifier()->verify($wrongInnerIssuer, VerificationPurpose::Release));
    }

    public function test_rejects_non_canonical_outer_or_inner_json(): void
    {
        $rawPayload = '{"format":"release.v1","kid":"rel-1","issuer":"flexcms-publisher","k":1,"k":2}';
        $sig = sodium_crypto_sign_detached('flexcms/release.v1'."\x00".$rawPayload, $this->releaseKp()['secret']);
        $envelope = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-1',
            'payloadB64' => base64_encode($rawPayload),
            'signatureB64' => base64_encode($sig),
        ]);

        $this->assertThrowsCode('duplicate_json_key', fn (): VerifiedPayload => $this->verifier()->verify($envelope, VerificationPurpose::Release));
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function generateKeypair(): array
    {
        $kp = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($kp);
        $public = sodium_crypto_sign_publickey($kp);

        return [
            'secret' => $secret,
            'public' => $public,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  non-empty-string  $secretKey
     */
    private function signEnvelope(string $format, string $kid, array $payload, string $secretKey): string
    {
        $rawPayload = CanonicalJson::encode($payload);
        $sig = sodium_crypto_sign_detached('flexcms/'.$format."\x00".$rawPayload, $secretKey);

        return CanonicalJson::encode([
            'format' => $format,
            'kid' => $kid,
            'payloadB64' => base64_encode($rawPayload),
            'signatureB64' => base64_encode($sig),
        ]);
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException with errorCode '{$expectedCode}'.");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function releaseKp(): array
    {
        return $this->releaseKp ?? throw new \LogicException('Fixture not initialized.');
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function entitlementKp(): array
    {
        return $this->entitlementKp ?? throw new \LogicException('Fixture not initialized.');
    }

    /** @return array{secret: non-empty-string, public: non-empty-string} */
    private function blockDataKp(): array
    {
        return $this->blockDataKp ?? throw new \LogicException('Fixture not initialized.');
    }

    private function verifier(): EnvelopeVerifier
    {
        return $this->verifier ?? throw new \LogicException('Fixture not initialized.');
    }
}
