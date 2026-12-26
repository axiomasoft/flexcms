<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedReceipt;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReceiptVerifier;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReceiptVerifier::class)]
final class ReceiptVerifierTest extends TestCase
{
    /** @var ?array{secret: non-empty-string, public: non-empty-string} */
    private ?array $entKp = null;

    private ?EnvelopeVerifier $envelopeVerifier = null;

    private ?ReceiptVerifier $verifier = null;

    private ?InstallationIdentity $identity = null;

    protected function setUp(): void
    {
        $this->entKp = $this->generateKeypair();
        $rootKp = $this->generateKeypair();

        $roots = new TrustRoots(
            version: 1,
            rootKid: 'root-1',
            rootPublicKeyB64: base64_encode($rootKp['public']),
            trustSetDigest: hash('sha256', 'receipt-trust'),
            keys: [
                new TrustKey('ent-1', 'flexcms-issuer', 'entitlement.v1', base64_encode($this->entKp()['public']), 'entitlement'),
            ],
            testOnly: true,
        );

        $this->envelopeVerifier = new EnvelopeVerifier($roots);
        $this->verifier = new ReceiptVerifier;
        $this->identity = new InstallationIdentity(
            installationId: 'inst-1',
            product: 'flexcms',
            profile: 'cms',
            domain: 'Example.COM',
            expectedIssuer: 'flexcms-issuer',
        );
    }

    public function test_verifies_valid_receipt_with_case_insensitive_domain_binding(): void
    {
        $env = $this->signReceipt($this->receiptData(['domain' => 'example.com']));
        $payload = $this->envelopeVerifier()->verify($env, VerificationPurpose::Entitlement);

        $receipt = $this->verifier()->verify($payload, $this->identity());

        self::assertSame('rcpt-1', $receipt->receiptId);
        self::assertSame(5, $receipt->sequence);
        self::assertSame('active', $receipt->mode);
        self::assertSame(['b1', 'b2'], $receipt->grantedReleases);
        self::assertCount(1, $receipt->addons);
        self::assertSame('studio/pickup', $receipt->addons[0]['packageId']);
    }

    public function test_rejects_identity_binding_mismatches(): void
    {
        $this->assertReceiptError('installation_mismatch', ['installationId' => 'inst-other']);
        $this->assertReceiptError('product_mismatch', ['product' => 'other']);
        $this->assertReceiptError('profile_mismatch', ['profile' => 'store']);
        $this->assertReceiptError('domain_mismatch', ['domain' => 'evil.example']);

        $env = $this->signReceipt($this->receiptData());
        $payload = $this->envelopeVerifier()->verify($env, VerificationPurpose::Entitlement);
        $wrongIssuer = new InstallationIdentity('inst-1', 'flexcms', 'cms', 'example.com', 'other-issuer');
        $this->assertThrowsCode('issuer_mismatch', fn (): VerifiedReceipt => $this->verifier()->verify($payload, $wrongIssuer));
    }

    public function test_rejects_invalid_enums_fields_and_addons(): void
    {
        $this->assertReceiptError('invalid_mode', ['mode' => 'suspended']);
        $this->assertReceiptError('invalid_run_grant', ['runGrant' => 'trial']);
        $this->assertReceiptError('invalid_profile', ['profile' => 'enterprise']);
        $this->assertReceiptError('invalid_sequence', ['sequence' => 0]);
        $this->assertReceiptError('unknown_field', ['unexpected' => true]);
        $this->assertReceiptError('invalid_granted_releases', ['grantedReleases' => ['']]);
        $this->assertReceiptError('invalid_addons', ['addons' => [['grantId' => 'g1', 'packageId' => 'p', 'versions' => ['1.0'], 'site' => 'main', 'reenable' => 'yes']]]);
        $this->assertReceiptError('missing_field', ['addons' => [['grantId' => 'g1']]]);

        $missing = $this->receiptData();
        unset($missing['licenseRef']);
        $payload = $this->envelopeVerifier()->verify($this->signReceipt($missing), VerificationPurpose::Entitlement);
        $this->assertThrowsCode('missing_field', fn (): VerifiedReceipt => $this->verifier()->verify($payload, $this->identity()));
    }

    /** @param array<string, mixed> $overrides */
    private function assertReceiptError(string $expectedCode, array $overrides): void
    {
        $payload = $this->envelopeVerifier()->verify($this->signReceipt($this->receiptData($overrides)), VerificationPurpose::Entitlement);
        $this->assertThrowsCode($expectedCode, fn (): VerifiedReceipt => $this->verifier()->verify($payload, $this->identity()));
    }

    /** @param array<string, mixed> $overrides
     *  @return array<string, mixed> */
    private function receiptData(array $overrides = []): array
    {
        return array_merge([
            'format' => 'entitlement.v1',
            'issuer' => 'flexcms-issuer',
            'kid' => 'ent-1',
            'sequence' => 5,
            'receiptId' => 'rcpt-1',
            'installationId' => 'inst-1',
            'licenseRef' => 'lic-1',
            'product' => 'flexcms',
            'profile' => 'cms',
            'domain' => 'example.com',
            'issuedAt' => '2026-12-26T00:00:00Z',
            'runGrant' => 'perpetual',
            'updatesUntil' => '2027-12-26T00:00:00Z',
            'grantedReleases' => ['b1', 'b2'],
            'addons' => [
                [
                    'grantId' => 'g1',
                    'packageId' => 'studio/pickup',
                    'versions' => ['1.0.0'],
                    'site' => 'default',
                    'reenable' => true,
                ],
            ],
            'mode' => 'active',
        ], $overrides);
    }

    /** @param array<string, mixed> $payload */
    private function signReceipt(array $payload): string
    {
        $raw = CanonicalJson::encode($payload);
        $sig = sodium_crypto_sign_detached('flexcms/entitlement.v1'."\x00".$raw, $this->entKp()['secret']);

        return CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'kid' => 'ent-1',
            'payloadB64' => base64_encode($raw),
            'signatureB64' => base64_encode($sig),
        ]);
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
    private function entKp(): array
    {
        return $this->entKp ?? throw new \LogicException('Fixture not initialized.');
    }

    private function envelopeVerifier(): EnvelopeVerifier
    {
        return $this->envelopeVerifier ?? throw new \LogicException('Fixture not initialized.');
    }

    private function verifier(): ReceiptVerifier
    {
        return $this->verifier ?? throw new \LogicException('Fixture not initialized.');
    }

    private function identity(): InstallationIdentity
    {
        return $this->identity ?? throw new \LogicException('Fixture not initialized.');
    }
}
