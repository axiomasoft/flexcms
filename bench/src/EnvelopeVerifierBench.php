<?php

declare(strict_types=1);

namespace FlexCMS\Bench;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;

#[BeforeMethods('setUp')]
final class EnvelopeVerifierBench
{
    private ?EnvelopeVerifier $verifier = null;

    private string $releaseEnvelopeBytes = '';

    private string $payloadJson = '';

    public function setUp(): void
    {
        $rootKeypair = sodium_crypto_sign_keypair();
        $rootPublicB64 = base64_encode(sodium_crypto_sign_publickey($rootKeypair));

        $releaseKeypair = sodium_crypto_sign_keypair();
        $releasePublicB64 = base64_encode(sodium_crypto_sign_publickey($releaseKeypair));
        $releaseSecret = sodium_crypto_sign_secretkey($releaseKeypair);

        $trustSet = CanonicalJson::encode([
            'algorithm' => 'Ed25519',
            'keys' => [
                [
                    'kid' => 'rel-key-2026',
                    'issuer' => 'axiomasoft-publisher',
                    'format' => 'release.v1',
                    'publicKeyB64' => $releasePublicB64,
                    'role' => 'release',
                ],
            ],
        ]);

        $trustRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: $trustSet,
            version: 1,
            rootKid: 'root-2026',
            rootPublicKeyB64: $rootPublicB64,
        );

        $this->verifier = new EnvelopeVerifier($trustRoots);

        $this->payloadJson = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-key-2026',
            'issuer' => 'axiomasoft-publisher',
            'releaseId' => '2026.12.26-studio.1',
            'profile' => 'studio',
            'issuedAt' => '2026-12-26T12:00:00Z',
            'artifacts' => [
                ['name' => 'app.tar.zst', 'sha256' => str_repeat('a', 64), 'bytes' => 14820912],
                ['name' => 'assets.tar.zst', 'sha256' => str_repeat('b', 64), 'bytes' => 982144],
            ],
            'schemaDigest' => str_repeat('c', 64),
            'blocksChecksum' => str_repeat('d', 64),
        ]);

        $message = 'flexcms/release.v1'."\x00".$this->payloadJson;
        $signature = sodium_crypto_sign_detached($message, $releaseSecret);

        $this->releaseEnvelopeBytes = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-key-2026',
            'payloadB64' => base64_encode($this->payloadJson),
            'signatureB64' => base64_encode($signature),
        ]);
    }

    #[Revs(50)]
    #[Iterations(5)]
    public function benchVerifyReleaseEnvelope(): void
    {
        $this->verifier()->verify($this->releaseEnvelopeBytes, VerificationPurpose::Release);
    }

    #[Revs(100)]
    #[Iterations(5)]
    public function benchCanonicalJsonDecodeStrict(): void
    {
        CanonicalJson::decodeStrictWithShape($this->payloadJson);
    }

    private function verifier(): EnvelopeVerifier
    {
        return $this->verifier ?? throw new \LogicException('Benchmark not initialized.');
    }
}
