<?php

declare(strict_types=1);

namespace Tests\Acceptance\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Bootstrap\ArtifactVerifier;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\Data\DatabaseConnectionSpec;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\InputStream;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
use FlexCMS\Delivery\Bootstrap\EmergencySwitch;
use FlexCMS\Delivery\Bootstrap\Input;
use FlexCMS\Delivery\Bootstrap\Preflight;
use FlexCMS\Delivery\Bootstrap\PrivateState;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Bootstrap\Setup;
use FlexCMS\Delivery\Bootstrap\SharedConfiguration;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Trust\ApplyReceipt;
use FlexCMS\Delivery\Trust\BlockDataVerifier;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\DeliveryRequest;
use FlexCMS\Delivery\Trust\Data\ExternalCheckpoint;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\RequestedAction;
use FlexCMS\Delivery\Trust\Data\RootProposal;
use FlexCMS\Delivery\Trust\Data\SequenceDecision;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\DeliveryVerifier;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\LocalPolicy;
use FlexCMS\Delivery\Trust\ReceiptVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\RotateTrust;
use FlexCMS\Delivery\Trust\SequenceGuard;
use FlexCMS\Delivery\Trust\TrustException;
use FlexCMS\Release\BuildSetup;
use FlexCMS\Release\SetupSources;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;
use Tests\Support\Publisher\TestReleasePackager;
use ZipArchive;

if (!class_exists(\FlexCMS\Delivery\Bootstrap\Setup::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    \FlexCMS\Release\LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 3).'/tools/release/BuildSetup.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherStore.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/ActivationEndpoint.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/DeliveryEndpoint.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/TestReleasePackager.php';
require_once dirname(__DIR__, 2).'/Issuer/Router.php';

final class BootstrapTrustTest extends TestCase
{
    private string $repoRoot;
    private string $examplesDir;
    private string $profile;
    private string $product;
    private string $tempRoot;

    /** @var list<resource> */
    private array $runningServers = [];

    private string $pgAppHost;
    private int $pgAppPort;
    private string $pgAppDb;
    private string $pgAppUser;
    private string $pgAppPass;

    private string $pgCtrlHost;
    private int $pgCtrlPort;
    private string $pgCtrlDb;
    private string $pgCtrlUser;
    private string $pgCtrlPass;

    private string $pgIssuerHost;
    private int $pgIssuerPort;
    private string $pgIssuerDb;
    private string $pgIssuerUser;
    private string $pgIssuerPass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->examplesDir = $this->repoRoot.'/plan/examples/installer';
        $this->profile = (string) (getenv('PROFILE') ?: 'cms');
        $this->product = $this->profile === 'store' ? 'flexstore' : 'flexcms';
        $this->tempRoot = sys_get_temp_dir().'/t05-run-'.bin2hex(random_bytes(5));
        mkdir($this->tempRoot, 0700, true);

        $this->pgAppHost = (string) (getenv('T05_APP_PG_HOST') ?: 't05-pg-app');
        $this->pgAppPort = (int) (getenv('T05_APP_PG_PORT') ?: 5432);
        $this->pgAppDb = (string) (getenv('T05_APP_PG_DB') ?: 't05_app');
        $this->pgAppUser = (string) (getenv('T05_APP_PG_USER') ?: 'postgres');
        $this->pgAppPass = (string) (getenv('T05_APP_PG_PASS') ?: 'postgres');

        $this->pgCtrlHost = (string) (getenv('T05_CONTROL_PG_HOST') ?: 't05-pg-control');
        $this->pgCtrlPort = (int) (getenv('T05_CONTROL_PG_PORT') ?: 5432);
        $this->pgCtrlDb = (string) (getenv('T05_CONTROL_PG_DB') ?: 't05_control');
        $this->pgCtrlUser = (string) (getenv('T05_CONTROL_PG_USER') ?: 'postgres');
        $this->pgCtrlPass = (string) (getenv('T05_CONTROL_PG_PASS') ?: 'postgres');

        $this->pgIssuerHost = (string) (getenv('T05_ISSUER_PG_HOST') ?: 't05-pg-issuer');
        $this->pgIssuerPort = (int) (getenv('T05_ISSUER_PG_PORT') ?: 5432);
        $this->pgIssuerDb = (string) (getenv('T05_ISSUER_PG_DB') ?: 't05_issuer');
        $this->pgIssuerUser = (string) (getenv('T05_ISSUER_PG_USER') ?: 'postgres');
        $this->pgIssuerPass = (string) (getenv('T05_ISSUER_PG_PASS') ?: 'postgres');
    }

    protected function tearDown(): void
    {
        foreach ($this->runningServers as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc);
                @proc_close($proc);
            }
        }
        $this->runningServers = [];
        $this->removeDir($this->tempRoot);
        parent::tearDown();
    }

    public function testCanonicalJsonAndAll14SignedInstallerVectorsAnd10PolicyCases(): void
    {
        // 1. Canonical JSON exact match with installer examples
        $intent = CanonicalJson::decodeStrict((string) file_get_contents($this->examplesDir.'/install/intent.json'));
        $privateState = CanonicalJson::decodeStrict((string) file_get_contents($this->examplesDir.'/install/private-state.json'));
        self::assertSame($privateState['intentHash'], CanonicalJson::digest($intent));
        self::assertSame($privateState['postconditionDigest'], LocalState::computePostconditionDigest($privateState['verified']));

        $roots = $this->loadExampleTrustRoots();
        $envVerifier = new EnvelopeVerifier($roots);
        $relVerifier = new ReleaseVerifier($envVerifier);
        $recVerifier = new ReceiptVerifier();
        $dlvVerifier = new DeliveryVerifier();
        $applyReceipt = new ApplyReceipt(new SequenceGuard());
        $policy = new LocalPolicy();

        // 2. All 14 signed vectors pass verification and ALL 14 fail on 1-bit flip
        $signedFiles = glob($this->examplesDir.'/signed/*.json') ?: [];
        sort($signedFiles);
        self::assertCount(14, $signedFiles);

        foreach ($signedFiles as $file) {
            $raw = (string) file_get_contents($file);
            $decoded = CanonicalJson::decodeStrict($raw);
            $purpose = match ($decoded['format']) {
                'entitlement.v1' => VerificationPurpose::Entitlement,
                'delivery.v1' => VerificationPurpose::Delivery,
                'block-data.v1' => VerificationPurpose::BlockData,
                'release.v1' => $decoded['kid'] === 'test-studio'
                    ? VerificationPurpose::StudioRelease
                    : VerificationPurpose::Release,
            };

            $verified = $envVerifier->verify($raw, $purpose);
            self::assertSame(hash('sha256', $raw), $verified->envelopeDigest);

            // Tamper 1 bit in decoded payload bytes -> MUST fail with invalid_signature
            $tamperedPayload = $verified->rawPayloadBytes;
            $lastIdx = strlen($tamperedPayload) - 1;
            $tamperedPayload[$lastIdx] = chr(ord($tamperedPayload[$lastIdx]) ^ 1);
            $tamperedEnv = CanonicalJson::encode([
                'format' => $decoded['format'],
                'kid' => $decoded['kid'],
                'payloadB64' => base64_encode($tamperedPayload),
                'signatureB64' => $decoded['signatureB64'],
            ]);
            $this->assertTrustExceptionCode(
                'invalid_signature',
                static fn () => $envVerifier->verify($tamperedEnv, $purpose),
            );

            // Inserting whitespace into already signed JSON bytes -> MUST fail with invalid_signature
            $spacedPayload = ' '.$verified->rawPayloadBytes;
            $spacedEnv = CanonicalJson::encode([
                'format' => $decoded['format'],
                'kid' => $decoded['kid'],
                'payloadB64' => base64_encode($spacedPayload),
                'signatureB64' => $decoded['signatureB64'],
            ]);
            $this->assertTrustExceptionCode(
                'invalid_signature',
                static fn () => $envVerifier->verify($spacedEnv, $purpose),
            );
        }

        // 3. Key role mismatch: studio release signed by test-studio submitted as official release -> key_role_mismatch
        $studioB1Raw = (string) file_get_contents($this->examplesDir.'/signed/b1-studio-1.json');
        $this->assertTrustExceptionCode(
            'key_role_mismatch',
            static fn () => $envVerifier->verify($studioB1Raw, VerificationPurpose::Release),
        );

        // 4. Duplicate JSON key MUST be rejected even when validly signed by real Ed25519 key!
        $liveKeyring = PublisherKeyring::generate(1, 'dup');
        $liveVerifier = new EnvelopeVerifier($liveKeyring->trustRoots());
        $entKey = $liveKeyring->keyForRole('entitlement');
        $dupPayload = '{"format":"entitlement.v1","format":"entitlement.v1","issuer":"'.$entKey['issuer'].'","kid":"'.$entKey['kid'].'"}';
        $dupSigned = $liveKeyring->signEnvelope('entitlement', [], $dupPayload);
        $this->assertTrustExceptionCode(
            'duplicate_json_key',
            static fn () => $liveVerifier->verify($dupSigned, VerificationPurpose::Entitlement),
        );

        // 5. Unknown kid rejected
        $unknownKidEnv = CanonicalJson::encode([
            'format' => 'entitlement.v1',
            'kid' => 'unknown-kid-xyz',
            'payloadB64' => base64_encode('{}'),
            'signatureB64' => base64_encode(str_repeat("\x01", 64)),
        ]);
        $this->assertTrustExceptionCode(
            'unknown_kid',
            static fn () => $envVerifier->verify($unknownKidEnv, VerificationPurpose::Entitlement),
        );

        // 6. All 10 cases from plan/examples/installer/releases/cases.json
        $identity = new InstallationIdentity('i1', 'flexstore', 'store', 'shop.example.test', 'issuer-test');
        $ent7Raw = (string) file_get_contents($this->examplesDir.'/signed/entitlement-7.json');
        $ent8Raw = (string) file_get_contents($this->examplesDir.'/signed/entitlement-8.json');
        $entConflictRaw = (string) file_get_contents($this->examplesDir.'/signed/entitlement-conflict.json');
        $b1Raw = (string) file_get_contents($this->examplesDir.'/signed/b1.json');
        $b2Raw = (string) file_get_contents($this->examplesDir.'/signed/b2.json');
        $b2StudioRaw = (string) file_get_contents($this->examplesDir.'/signed/b2-studio-1.json');
        $b2WrongBaseRaw = (string) file_get_contents($this->examplesDir.'/signed/b2-studio-wrong-base.json');
        $dlvB1Raw = (string) file_get_contents($this->examplesDir.'/signed/delivery-b1.json');

        $ent7 = $recVerifier->verify($envVerifier->verify($ent7Raw, VerificationPurpose::Entitlement), $identity);
        $ent8 = $recVerifier->verify($envVerifier->verify($ent8Raw, VerificationPurpose::Entitlement), $identity);
        $entConflict = $recVerifier->verify($envVerifier->verify($entConflictRaw, VerificationPurpose::Entitlement), $identity);

        // Foreign product / installationId on receipt rejected
        $this->assertTrustExceptionCode(
            'product_mismatch',
            static fn () => $recVerifier->verify(
                $envVerifier->verify($ent7Raw, VerificationPurpose::Entitlement),
                new InstallationIdentity('i1', 'flexcms', 'store', 'shop.example.test'),
            ),
        );
        $this->assertTrustExceptionCode(
            'installation_mismatch',
            static fn () => $recVerifier->verify(
                $envVerifier->verify($ent7Raw, VerificationPurpose::Entitlement),
                new InstallationIdentity('i-other', 'flexstore', 'store', 'shop.example.test'),
            ),
        );

        $platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'];

        // Case 1: first-install
        $tFirst = new DateTimeImmutable('2026-12-15T06:05:00Z');
        $b1Manifest = $relVerifier->verify(
            $envVerifier->verify($b1Raw, VerificationPurpose::Release),
            new ReleaseExpectation('flexstore', 'store', $platform, $tFirst, false, [], $ent7->grantedReleases),
        );
        $dlvB1 = $dlvVerifier->verify(
            $envVerifier->verify($dlvB1Raw, VerificationPurpose::Delivery),
            new DeliveryRequest('i1', 'b1', null, $b1Manifest->artifactDigest, $tFirst),
        );
        self::assertSame($b1Manifest->artifactDigest, $dlvB1->digest);
        $dec1 = $policy->decide($identity, $ent7, new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE, 'b1'), $tFirst);
        self::assertTrue($dec1->allowed);
        self::assertSame('verify_artifact', $dec1->code);

        // Case 2: expired-delivery at exact validUntil (2026-12-15T06:15:00Z -> renew_delivery)
        $tExpired = new DateTimeImmutable('2026-12-15T06:15:00Z');
        $this->assertTrustExceptionCode(
            'renew_delivery',
            static fn () => $dlvVerifier->verify(
                $envVerifier->verify($dlvB1Raw, VerificationPurpose::Delivery),
                new DeliveryRequest('i1', 'b1', null, $b1Manifest->artifactDigest, $tExpired),
            ),
        );

        // Case 3: wrong-base (b2-studio-wrong-base -> base_manifest_mismatch)
        $this->assertTrustExceptionCode(
            'base_manifest_mismatch',
            static fn () => $relVerifier->verify(
                $envVerifier->verify($b2WrongBaseRaw, VerificationPurpose::StudioRelease),
                new ReleaseExpectation('flexstore', 'store', $platform, $tFirst, true, ['studio-test'], $ent7->grantedReleases, $b2Raw),
            ),
        );

        // Case 4: same-sequence-changed-bytes (entitlement-7 then exact replay OK, then conflict -> sequence_conflict)
        $d7 = $applyReceipt->handle($ent7, null);
        self::assertSame(SequenceDecision::STATUS_NEW, $d7->decision);
        $d7Replay = $applyReceipt->handle($ent7, $d7->floor);
        self::assertSame(SequenceDecision::STATUS_EXACT_REPLAY, $d7Replay->decision);
        $this->assertTrustExceptionCode(
            'sequence_conflict',
            static fn () => $applyReceipt->handle($entConflict, $d7->floor),
        );
        self::assertSame(7, $d7->floor->maxSequence);
        self::assertSame($ent7->envelopeDigest, $d7->floor->lastDigest);

        // Case 5: older-policy (accept 8, then reject 7 -> sequence_regression)
        $d8 = $applyReceipt->handle($ent8, $d7->floor);
        self::assertSame(SequenceDecision::STATUS_NEW, $d8->decision);
        self::assertSame(8, $d8->floor->maxSequence);
        $this->assertTrustExceptionCode(
            'sequence_regression',
            static fn () => $applyReceipt->handle($ent7, $d8->floor),
        );

        // External checkpoint rollback guard
        $aheadCheckpoint = new ExternalCheckpoint($d7->floor->stream, 8, $ent8->envelopeDigest);
        $this->assertTrustExceptionCode(
            'checkpoint_rollback_detected',
            static fn () => $applyReceipt->handle($ent7, $d7->floor, $aheadCheckpoint),
        );

        // Case 6 & 7: entitlement-8 sales_restricted allows existing-order, blocks new-sale
        $tDec17 = new DateTimeImmutable('2026-12-17T10:00:00Z');
        $decExisting = $policy->decide($identity, $ent8, new RequestedAction(RequestedAction::ACTION_EXISTING_ORDER, null, null, 'K1'), $tDec17);
        self::assertTrue($decExisting->allowed);
        self::assertSame('read_after_authorization', $decExisting->code);

        $decNewSale = $policy->decide($identity, $ent8, new RequestedAction(RequestedAction::ACTION_NEW_SALE), $tDec17);
        self::assertFalse($decNewSale->allowed);
        self::assertSame('store_restricted', $decNewSale->code);

        // Case 8 (T05-R1-16): forbidden-data (pickup-invalid-field has forbidden "script" field -> unknown_field; valid pickup-terms accepted)
        $blockVerifier = new BlockDataVerifier();
        $pickupValidRaw = (string) file_get_contents($this->examplesDir.'/signed/pickup-terms.json');
        $pickupValidData = $blockVerifier->verify($envVerifier->verify($pickupValidRaw, VerificationPurpose::BlockData));
        self::assertSame('pickup.terms', $pickupValidData['packageId']);

        $pickupForbiddenRaw = (string) file_get_contents($this->examplesDir.'/signed/pickup-invalid-field.json');
        $this->assertTrustExceptionCode(
            'unknown_field',
            static fn () => $blockVerifier->verify($envVerifier->verify($pickupForbiddenRaw, VerificationPurpose::BlockData)),
        );

        // Case 9: studio-base-not-granted (b4 -> no_grant)
        $decB4 = $policy->decide($identity, $ent7, new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE, 'b4'), $tFirst);
        self::assertFalse($decB4->allowed);
        self::assertSame('no_grant', $decB4->code);

        // Case 10: offline-already-granted after updatesUntil (2027-01-05) with perpetual runGrant
        $tJan2027 = new DateTimeImmutable('2027-01-05T06:00:00Z');
        $b2StudioManifest = $relVerifier->verify(
            $envVerifier->verify($b2StudioRaw, VerificationPurpose::StudioRelease),
            new ReleaseExpectation('flexstore', 'store', $platform, $tJan2027, true, ['studio-test'], $ent7->grantedReleases, $b2Raw, true),
        );
        self::assertSame('b2', $b2StudioManifest->baseReleaseId);
        $decOffline = $policy->decide($identity, $ent7, new RequestedAction(RequestedAction::ACTION_OFFLINE_LOCAL_COPY, 'b2-studio-1', 'b2'), $tJan2027);
        self::assertTrue($decOffline->allowed);
        self::assertSame('verify_local_copy', $decOffline->code);
    }

    public function testTrustRootRotationVectorAndAllNegativeMutations(): void
    {
        $rot = CanonicalJson::decodeStrict((string) file_get_contents($this->examplesDir.'/rotation.json'));
        $trustSetBytes = (string) file_get_contents($this->examplesDir.'/trust-test.json');
        $initialRoots = $this->loadExampleTrustRoots();
        $rotator = new RotateTrust();
        $now = new DateTimeImmutable('2026-12-15T06:00:00Z');

        // 1. accept_exact_successor (v1 -> v2)
        $proposal = new RootProposal($rot['payloadB64'], $rot['signatures'], $trustSetBytes);
        $rotated = $rotator->verify($initialRoots, $proposal, $now);
        self::assertSame(2, $rotated->version);
        self::assertSame(1, $rotated->previous);
        self::assertSame('fixture-root-2', $rotated->kid);
        self::assertSame(hash('sha256', $trustSetBytes), $rotated->trustSetDigest);

        // 2. reject_missing_previous_signature
        $this->assertTrustExceptionCode(
            'reject_missing_previous_signature',
            static fn () => $rotator->verify($initialRoots, new RootProposal($rot['payloadB64'], [$rot['signatures'][1]], $trustSetBytes), $now),
        );

        // 3. reject_missing_next_signature
        $this->assertTrustExceptionCode(
            'reject_missing_next_signature',
            static fn () => $rotator->verify($initialRoots, new RootProposal($rot['payloadB64'], [$rot['signatures'][0]], $trustSetBytes), $now),
        );

        // 4. reject_changed_trust_set
        $mutatedTrustSet = str_replace('test-a', 'test-z', $trustSetBytes);
        $this->assertTrustExceptionCode(
            'reject_changed_trust_set',
            static fn () => $rotator->verify($initialRoots, new RootProposal($rot['payloadB64'], $rot['signatures'], $mutatedTrustSet), $now),
        );

        // 5. reject_replayed_version (re-applying v2 onto already-rotated v2)
        $this->assertTrustExceptionCode(
            'reject_replayed_version',
            static fn () => $rotator->verify($rotated->roots, $proposal, $now),
        );

        // 6. Expired rotation window
        $this->assertTrustExceptionCode(
            'trust_root_expired',
            static fn () => $rotator->verify($initialRoots, $proposal, new DateTimeImmutable('2027-02-01T00:00:00Z')),
        );

        // 7. End-to-end live keyring rotation: v2 artifact rejected under v1 roots, accepted after verified rotation!
        $kr1 = PublisherKeyring::generate(1, 'v1');
        $kr2 = PublisherKeyring::generate(2, 'v2');
        $relV2 = TestReleasePackager::buildSignedRelease($kr2, $this->tempRoot.'/rot-rel', 'b2', $this->product, $this->profile, 2);

        $verifierV1 = new EnvelopeVerifier($kr1->trustRoots());
        $this->assertTrustExceptionCode(
            'unknown_kid',
            static fn () => $verifierV1->verify($relV2['manifestEnvelope'], VerificationPurpose::Release),
        );

        $rotSigned = $kr1->signRootRotation($kr2, '2026-12-01T00:00:00Z', '2027-12-31T23:59:59Z');
        $verifiedV2 = $rotator->verify(
            $kr1->trustRoots(),
            new RootProposal($rotSigned['payloadB64'], $rotSigned['signatures'], $rotSigned['trustSetRawBytes']),
            new DateTimeImmutable('2026-12-17T00:00:00Z'),
        );
        self::assertSame(2, $verifiedV2->version);

        $verifierV2 = new EnvelopeVerifier($verifiedV2->roots);
        $payloadV2 = $verifierV2->verify($relV2['manifestEnvelope'], VerificationPurpose::Release);
        self::assertSame('b2', $payloadV2->data['releaseId']);
    }

    public function testInputNormalizerDialogueAndStdinEquivalenceAndSecretRefusal(): void
    {
        $reader = new Input();
        $targetDir = $this->tempRoot.'/input-equiv';

        $jsonPayload = [
            'installationId' => 'i-eq',
            'activationId' => 'a-eq',
            'operationId' => '019bf6ad-1656-7a8a-838b-5caf55918199',
            'profile' => $this->profile,
            'domain' => 'equiv.example.test',
            'targetDir' => $targetDir,
            'desiredRelease' => 'b1',
            'issuerBaseUrl' => 'http://127.0.0.1:18080',
            'catalogBaseUrl' => 'http://127.0.0.1:18080',
            'testMode' => true,
            'activationKey' => 'KEY-STDIN-EQ-1234',
            'appDb' => [
                'host' => $this->pgAppHost,
                'port' => $this->pgAppPort,
                'database' => $this->pgAppDb,
                'username' => $this->pgAppUser,
                'password' => 'APP-PASS-EQ-1234',
                'marker' => 'app-eq-01',
            ],
            'controlDb' => [
                'host' => $this->pgCtrlHost,
                'port' => $this->pgCtrlPort,
                'database' => $this->pgCtrlDb,
                'username' => $this->pgCtrlUser,
                'password' => 'CTRL-PASS-EQ-1234',
                'marker' => 'ctrl-eq-01',
            ],
            'adminEmail' => 'admin@equiv.example.test',
            'adminPassword' => 'ADMIN-PASS-EQ-1234',
        ];

        $fromStdin = $reader->read(
            ['--profile='.$this->profile, '--domain=equiv.example.test'],
            InputStream::fromJsonStdin(CanonicalJson::encode($jsonPayload)),
        );

        $fromDialogue = $reader->read(
            ['--profile='.$this->profile, '--domain=equiv.example.test'],
            InputStream::fromInteractiveLines([
                $targetDir,
                'b1',
                'http://127.0.0.1:18080',
                'http://127.0.0.1:18080',
                'yes',
                'KEY-STDIN-EQ-1234',
                $this->pgAppHost,
                (string) $this->pgAppPort,
                $this->pgAppDb,
                $this->pgAppUser,
                'APP-PASS-EQ-1234',
                'app-eq-01',
                $this->pgCtrlHost,
                (string) $this->pgCtrlPort,
                $this->pgCtrlDb,
                $this->pgCtrlUser,
                'CTRL-PASS-EQ-1234',
                'ctrl-eq-01',
                'admin@equiv.example.test',
                'ADMIN-PASS-EQ-1234',
                'i-eq',
                'a-eq',
                '019bf6ad-1656-7a8a-838b-5caf55918199',
            ]),
        );

        self::assertSame($fromStdin->intentPayload(), $fromDialogue->intentPayload());
        self::assertSame($fromStdin->intentHash(), $fromDialogue->intentHash());

        // 0600 file accepted; 0644 file rejected
        $inputFile = $this->tempRoot.'/input-secret.json';
        file_put_contents($inputFile, CanonicalJson::encode($jsonPayload));
        chmod($inputFile, 0644);
        $this->assertBootstrapExceptionCode(
            'insecure_input_file_permissions',
            static fn () => $reader->read(['--input-file='.$inputFile], InputStream::fromJsonStdin('')),
        );
        chmod($inputFile, 0600);
        $fromFile = $reader->read(['--input-file='.$inputFile], InputStream::fromJsonStdin(''));
        self::assertSame($fromStdin->intentHash(), $fromFile->intentHash());

        // Secrets in CLI arguments MUST be refused
        foreach ([
            ['--activation-key=LEAKED'],
            ['--admin-password=LEAKED'],
            ['--issuer-url=https://user:secretpass@issuer.example.test'],
        ] as $badArgs) {
            $this->assertBootstrapExceptionCode(
                'secret_in_cli_arguments',
                static fn () => $reader->read($badArgs, InputStream::fromJsonStdin(CanonicalJson::encode($jsonPayload))),
            );
        }
    }

    public function testPreflightRejectsUnsupportedEnvironmentBeforeAnyNetworkCall(): void
    {
        $store = $this->freshIssuerStore();
        $beforeActivations = $store->countActivations();

        $baseInput = $this->makeSetupInput($this->tempRoot.'/preflight-target', 'http://127.0.0.1:1', 'KEY-PF', 'pf-i1', 'pf-a1');
        $fakeDbOk = static fn (DatabaseConnectionSpec $s): array => [
            'connected' => true,
            'serverVersionNum' => 170012,
            'identity' => "127.0.0.1:5432/{$s->database}#{$s->marker}",
            'userTables' => [],
        ];

        // 1. Autoload violation caught when vendor/autoload.php is present in included files
        $rAutoload = (new Preflight(
            enforceNoAutoload: true,
            includedFilesProvider: static fn (): array => ['/app/flex-setup.php', '/app/vendor/autoload.php'],
            databaseProbe: $fakeDbOk,
        ))->inspect($baseInput);
        self::assertFalse($rAutoload->passed);
        self::assertSame('autoload_violation', $rAutoload->firstErrorCode);
        self::assertTrue($rAutoload->autoloadLoaded);

        // 2. Unsupported PHP version
        $rPhp = (new Preflight(
            enforceNoAutoload: false,
            phpVersionProvider: static fn (): string => '8.4.1',
            databaseProbe: $fakeDbOk,
        ))->inspect($baseInput);
        self::assertFalse($rPhp->passed);
        self::assertSame('unsupported_php_version', $rPhp->firstErrorCode);

        // 3. Missing required extension
        $rExt = (new Preflight(
            enforceNoAutoload: false,
            extensionLoadedProvider: static fn (string $ext): bool => $ext !== 'sodium',
            databaseProbe: $fakeDbOk,
        ))->inspect($baseInput);
        self::assertFalse($rExt->passed);
        self::assertSame('missing_extensions', $rExt->firstErrorCode);
        self::assertSame(['sodium'], $rExt->missingExtensions);

        // 4. Insufficient free disk space
        $rDisk = (new Preflight(
            enforceNoAutoload: false,
            diskFreeSpaceProvider: static fn (): float => 1024.0,
            databaseProbe: $fakeDbOk,
        ))->inspect($baseInput);
        self::assertFalse($rDisk->passed);
        self::assertSame('insufficient_disk_space', $rDisk->firstErrorCode);

        // 5. Same physical DB for app & control -> db_not_separate
        $sameDbInput = new SetupInput(
            installationId: $baseInput->installationId,
            activationId: $baseInput->activationId,
            operationId: $baseInput->operationId,
            profile: $baseInput->profile,
            product: $baseInput->product,
            domain: $baseInput->domain,
            desiredRelease: $baseInput->desiredRelease,
            testMode: true,
            location: $baseInput->location,
            appDb: $baseInput->appDb,
            controlDb: $baseInput->appDb,
            activationKey: $baseInput->activationKey,
            adminEmail: $baseInput->adminEmail,
            adminPassword: $baseInput->adminPassword,
            issuerBaseUrl: $baseInput->issuerBaseUrl,
            catalogBaseUrl: $baseInput->catalogBaseUrl,
        );
        $rSameDb = (new Preflight(enforceNoAutoload: false))->inspect($sameDbInput);
        self::assertFalse($rSameDb->passed);
        self::assertSame('db_not_separate', $rSameDb->firstErrorCode);

        // 6. Foreign non-empty target directory
        $dirtyDir = $this->tempRoot.'/dirty-target';
        mkdir($dirtyDir, 0700, true);
        file_put_contents($dirtyDir.'/foreign.php', '<?php echo 1;');
        $dirtyInput = $this->makeSetupInput($dirtyDir, 'http://127.0.0.1:1', 'KEY-PF', 'pf-i2', 'pf-a2');
        $rDirty = (new Preflight(enforceNoAutoload: false, databaseProbe: $fakeDbOk))->inspect($dirtyInput);
        self::assertFalse($rDirty->passed);
        self::assertSame('non_empty_foreign_target', $rDirty->firstErrorCode);

        // Zero activations consumed
        self::assertSame($beforeActivations, $store->countActivations());
    }

    public function testExclusiveLockBlocksSecondConcurrentProcess(): void
    {
        $loc = new InstallLocation($this->tempRoot.'/lock-test');
        $lockService = new ReleaseLock();
        $handle = $lockService->acquire($loc, 'op-lock-1');

        try {
            $script = <<<'PHP'
require_once $argv[1].'/tools/release/LocalAutoload.php';
FlexCMS\Release\LocalAutoload::register($argv[1]);
$loc = new FlexCMS\Delivery\Bootstrap\Data\InstallLocation($argv[2]);
try {
    (new FlexCMS\Delivery\Bootstrap\ReleaseLock())->acquire($loc, 'op-lock-2');
    echo "ACQUIRED\n";
    exit(0);
} catch (FlexCMS\Delivery\Bootstrap\BootstrapException $e) {
    echo $e->errorCode."\n";
    exit(10);
}
PHP;
            $cmd = [PHP_BINARY, '-r', $script, $this->repoRoot, $loc->rootDir];
            $proc = $this->runCommand($cmd, $this->tempRoot);
            self::assertSame(10, $proc['exitCode']);
            self::assertSame('lock_busy', trim($proc['stdout']));

            // Original lock still verified
            $lockService->verify($handle);
        } finally {
            $lockService->release($handle);
        }
    }

    public function testStandaloneFlexSetupInEmptyDirDroppedResponseSingleActivationAndZeroAutoload(): void
    {
        $store = $this->freshIssuerStore();
        // T05-R1-16 (option 1): Unified reproducible fixture keyring matching BuildSetup --fixture-trust!
        $keyring = PublisherKeyring::deterministicTestFixture(1);
        $canaryKey = 'CANARY-KEY-ACT-884422';
        $canaryDbPass = $this->pgAppPass;
        $canaryAdminPass = 'CANARY-ADMIN-PASS-773311!';

        $domain = $this->profile === 'store' ? 'shop.example.test' : 'cms.example.test';
        $store->seedLicense(
            licenseRef: 'lic-e2e-1',
            rawActivationKey: $canaryKey,
            product: $this->product,
            profile: $this->profile,
            allowedDomain: $domain,
            grantedReleases: ['b1', 'b2'],
        );

        $relB1 = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/releases-src',
            releaseId: 'b1',
            product: $this->product,
            profile: $this->profile,
            sequence: 1,
        );
        $store->seedRelease(
            releaseId: 'b1',
            product: $this->product,
            profile: $this->profile,
            baseReleaseId: null,
            artifactDigest: $relB1['artifactDigest'],
            artifactPath: $relB1['archivePath'],
            manifestEnvelopeJson: $relB1['manifestEnvelope'],
            baseManifestEnvelopeJson: null,
            fileInventory: $relB1['fileInventory'],
        );

        // Start real isolated Test Issuer HTTP server
        $serverUrl = $this->startIssuerServer($keyring);

        // Build standalone flex-setup.php deterministically into a COMPLETELY EMPTY directory
        // If T05_DELIVERED_FLEX_SETUP is provided, run e2e on its EXACT bytes and assert SHA-256 identity!
        $emptyDir = $this->tempRoot.'/empty-host';
        mkdir($emptyDir, 0700, true);
        $builder = new BuildSetup();
        $sources = SetupSources::discover($this->repoRoot);
        $artCheck = $builder->build($sources, $keyring->trustRoots(), $this->tempRoot.'/flex-setup-check.php');
        $deliveredPath = (string) (getenv('T05_DELIVERED_FLEX_SETUP') ?: '');
        if ($deliveredPath !== '' && is_file($deliveredPath)) {
            $deliveredSha = (string) hash_file('sha256', $deliveredPath);
            self::assertSame($artCheck->sha256, $deliveredSha, 'Delivered flex-setup.php SHA-256 must exactly match deterministic BuildSetup output.');
            copy($deliveredPath, $emptyDir.'/flex-setup.php');
            chmod($emptyDir.'/flex-setup.php', 0755);
            self::assertSame($deliveredSha, (string) hash_file('sha256', $emptyDir.'/flex-setup.php'));
        } else {
            $art1 = $builder->build($sources, $keyring->trustRoots(), $emptyDir.'/flex-setup.php');
            self::assertSame($artCheck->sha256, $art1->sha256, 'BuildSetup output must be bit-for-bit deterministic.');
        }
        @unlink($this->tempRoot.'/flex-setup-check.php');

        // 1. Self-check in completely empty directory: ZERO vendor/autoload.php!
        $selfCheck = $this->runCommand([PHP_BINARY, 'flex-setup.php', 'self-check'], $emptyDir);
        self::assertSame(0, $selfCheck['exitCode'], $selfCheck['stderr']);
        $selfData = CanonicalJson::decodeStrict(trim($selfCheck['stdout']));
        self::assertTrue($selfData['ok']);
        self::assertFalse($selfData['autoloadLoaded']);
        self::assertSame([realpath($emptyDir.'/flex-setup.php')], $selfData['includedFiles']);

        // 2. verify-env in empty directory against real PG17 app & control DBs
        $installPayload = [
            'installationId' => 'i-e2e-1',
            'activationId' => 'a-e2e-1',
            'operationId' => '019bf6ad-1656-7a8a-838b-5caf55918101',
            'profile' => $this->profile,
            'product' => $this->product,
            'domain' => $domain,
            'targetDir' => $emptyDir,
            'desiredRelease' => 'b1',
            'issuerBaseUrl' => $serverUrl,
            'catalogBaseUrl' => $serverUrl,
            'testMode' => true,
            'activationKey' => $canaryKey,
            'appDb' => [
                'host' => $this->pgAppHost,
                'port' => $this->pgAppPort,
                'database' => $this->pgAppDb,
                'username' => $this->pgAppUser,
                'password' => $canaryDbPass,
                'marker' => 'app-e2e-01',
            ],
            'controlDb' => [
                'host' => $this->pgCtrlHost,
                'port' => $this->pgCtrlPort,
                'database' => $this->pgCtrlDb,
                'username' => $this->pgCtrlUser,
                'password' => $this->pgCtrlPass,
                'marker' => 'ctrl-e2e-01',
            ],
            'adminEmail' => 'admin@'.$domain,
            'adminPassword' => $canaryAdminPass,
        ];

        $verifyEnv = $this->runCommand(
            [PHP_BINARY, 'flex-setup.php', 'verify-env', '--profile='.$this->profile, '--domain='.$domain],
            $emptyDir,
            CanonicalJson::encode($installPayload),
        );
        self::assertSame(0, $verifyEnv['exitCode'], $verifyEnv['stdout'].$verifyEnv['stderr']);
        $envData = CanonicalJson::decodeStrict(trim($verifyEnv['stdout']));
        self::assertTrue($envData['ok']);
        self::assertFalse($envData['autoloadLoaded']);
        self::assertTrue($envData['appDbConnected']);
        self::assertTrue($envData['controlDbConnected']);
        self::assertTrue($envData['databasesSeparate']);
        self::assertSame([realpath($emptyDir.'/flex-setup.php')], $envData['includedFiles']);

        // 3. First install attempt: drop HTTP response IMMEDIATELY AFTER publisher commits activation in PG!
        $droppedPayload = $installPayload;
        $droppedPayload['dropAfterCommit'] = true;
        $run1 = $this->runCommand(
            [PHP_BINARY, 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain='.$domain],
            $emptyDir,
            CanonicalJson::encode($droppedPayload),
        );
        self::assertSame(1, $run1['exitCode']);
        $res1 = CanonicalJson::decodeStrict(trim($run1['stdout']));
        self::assertFalse($res1['ok']);
        self::assertSame('network_response_lost', $res1['errorCode']);
        self::assertFalse($res1['autoloadLoadedBeforeHandoff']);
        self::assertFalse(file_exists($emptyDir.'/current'), 'Public current link must NOT open after dropped activation.');

        // Observe publisher DB via brand-new independent PG connection (distinct PID): EXACTLY 1 activation committed!
        $observer = PublisherStore::connectPgsql($this->pgIssuerHost, $this->pgIssuerPort, $this->pgIssuerDb, $this->pgIssuerUser, $this->pgIssuerPass);
        self::assertNotSame($store->backendPid(), $observer->backendPid());
        self::assertSame(1, $observer->countActivations());

        // 4. Negative check: resuming with CHANGED intent (different domain) MUST fail without creating second activation!
        $wrongIntentPayload = $installPayload;
        $wrongIntentPayload['domain'] = 'changed.example.test';
        $runWrong = $this->runCommand(
            [PHP_BINARY, 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain=changed.example.test'],
            $emptyDir,
            CanonicalJson::encode($wrongIntentPayload),
        );
        self::assertSame(1, $runWrong['exitCode']);
        $resWrong = CanonicalJson::decodeStrict(trim($runWrong['stdout']));
        self::assertFalse($resWrong['ok']);
        self::assertSame('intent_mismatch', $resWrong['errorCode']);
        self::assertSame(1, $observer->countActivations());

        // 5. Resume with original intent: reconciles via GET lookup (0 new POST!), verifies archive & tree, creates app.key, hands off to Stage 1 child!
        $run2 = $this->runCommand(
            [PHP_BINARY, 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain='.$domain],
            $emptyDir,
            CanonicalJson::encode($installPayload),
        );
        self::assertSame(0, $run2['exitCode'], $run2['stdout'].$run2['stderr']);
        $res2 = CanonicalJson::decodeStrict(trim($run2['stdout']));
        self::assertTrue($res2['ok']);
        self::assertSame('handed_off', $res2['stage']);
        self::assertFalse($res2['autoloadLoadedBeforeHandoff']);
        self::assertSame([realpath($emptyDir.'/flex-setup.php')], $res2['includedFilesBeforeHandoff']);
        self::assertSame(0, $res2['diagnostics']['activationCalls'], 'Resume after dropped POST must reconcile via GET lookup, not POST again.');
        self::assertSame(1, $res2['diagnostics']['lookupCalls']);
        self::assertSame(1, $observer->countActivations(), 'Exactly ONE activation in publisher DB after drop + retry.');

        // Verify T06 handoff artifacts exist in protected locations
        $verifiedTreePath = (string) $res2['verifiedTreePath'];
        $configPath = (string) $res2['configPath'];
        $statePath = (string) $res2['privateStatePath'];
        self::assertDirectoryExists($verifiedTreePath);
        self::assertFileExists($verifiedTreePath.'/vendor/autoload.php');
        self::assertFileExists($verifiedTreePath.'/artisan');
        self::assertFileExists($configPath);
        self::assertFileExists($statePath);
        self::assertFileExists($emptyDir.'/shared/secrets/app.key');
        self::assertFileExists($emptyDir.'/private/verified/receipt.json');
        self::assertFileExists($emptyDir.'/private/verified/manifest.json');
        self::assertSame(0600, fileperms($statePath) & 0777);
        self::assertSame(0600, fileperms($emptyDir.'/shared/secrets/app.key') & 0777);

        $savedState = CanonicalJson::decodeStrict((string) file_get_contents($statePath));
        self::assertSame('handed_off', $savedState['stage']);
        self::assertNotEmpty($savedState['stage1CommitToken']);
        self::assertSame($relB1['artifactDigest'], $savedState['verified']['artifactDigest']);

        // 6. Secret leak audit across ALL outputs, logs, private state, shared config, and publisher audit DB!
        $appKeyRaw = trim((string) file_get_contents($emptyDir.'/shared/secrets/app.key'));
        $canaries = [$canaryKey, $canaryAdminPass, $appKeyRaw];
        $inspectedBlobs = [
            'run1_stdout' => $run1['stdout'],
            'run1_stderr' => $run1['stderr'],
            'run2_stdout' => $run2['stdout'],
            'run2_stderr' => $run2['stderr'],
            'runWrong_stdout' => $runWrong['stdout'],
            'private_state' => (string) file_get_contents($statePath),
            'setup_log' => (string) file_get_contents($emptyDir.'/private/setup.log'),
            'shared_config' => (string) file_get_contents($configPath),
            'issuer_audit' => CanonicalJson::encode($observer->allAuditEvents()),
        ];
        foreach ($inspectedBlobs as $label => $blob) {
            foreach ($canaries as $secret) {
                self::assertStringNotContainsString($secret, $blob, "Secret leaked in {$label}!");
            }
        }
    }

    public function testStudioReleaseDualSignatureVerificationAndRejections(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'studio');
        $key = 'KEY-STUDIO-9900';
        $domain = 'studio.example.test';

        $store->seedLicense('lic-studio-1', $key, $this->product, $this->profile, $domain, ['b1']);

        $relB1 = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/st-rel', 'b1', $this->product, $this->profile, 1);
        $b1Digest = hash('sha256', $relB1['manifestEnvelope']);
        $relB1Studio = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/st-rel',
            releaseId: 'b1-studio-1',
            product: $this->product,
            profile: $this->profile,
            sequence: 101,
            isStudio: true,
            baseReleaseId: 'b1',
            baseManifestDigest: $b1Digest,
            baseRelease: $relB1,
        );
        $relBadBase = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/st-rel',
            releaseId: 'b1-studio-bad',
            product: $this->product,
            profile: $this->profile,
            sequence: 102,
            isStudio: true,
            baseReleaseId: 'b1',
            baseManifestDigest: str_repeat('a', 64),
            baseRelease: $relB1,
        );

        $store->seedRelease('b1', $this->product, $this->profile, null, $relB1['artifactDigest'], $relB1['archivePath'], $relB1['manifestEnvelope'], null, $relB1['fileInventory']);
        $store->seedRelease('b1-studio-1', $this->product, $this->profile, 'b1', $relB1Studio['artifactDigest'], $relB1Studio['archivePath'], $relB1Studio['manifestEnvelope'], $relB1['manifestEnvelope'], $relB1Studio['fileInventory']);
        $store->seedRelease('b1-studio-bad', $this->product, $this->profile, 'b1', $relBadBase['artifactDigest'], $relBadBase['archivePath'], $relBadBase['manifestEnvelope'], $relB1['manifestEnvelope'], $relBadBase['fileInventory']);

        $serverUrl = $this->startIssuerServer($keyring);
        $setup = new Setup($keyring->trustRoots(['studio-test']), new Preflight(enforceNoAutoload: false));

        // 1. Negative: studio build when allowStudio=false -> studio_not_authorized
        $dirDeny = $this->tempRoot.'/studio-deny';
        mkdir($dirDeny, 0700, true);
        $inDeny = $this->makeSetupInput($dirDeny, $serverUrl, $key, 'st-i-deny', 'st-a-deny', $domain, 'b1-studio-1', false);
        $rDeny = $setup->run($inDeny, null, false);
        self::assertFalse($rDeny->ok);
        self::assertSame('studio_not_authorized', $rDeny->errorCode);

        // 2. Negative: studio build with mismatched baseManifestDigest -> base_manifest_mismatch
        $store->resetSchema();
        $store->seedLicense('lic-studio-1', $key, $this->product, $this->profile, $domain, ['b1']);
        $store->seedRelease('b1', $this->product, $this->profile, null, $relB1['artifactDigest'], $relB1['archivePath'], $relB1['manifestEnvelope'], null, $relB1['fileInventory']);
        $store->seedRelease('b1-studio-bad', $this->product, $this->profile, 'b1', $relBadBase['artifactDigest'], $relBadBase['archivePath'], $relBadBase['manifestEnvelope'], $relB1['manifestEnvelope'], $relBadBase['fileInventory']);
        $dirBad = $this->tempRoot.'/studio-bad';
        mkdir($dirBad, 0700, true);
        $inBad = $this->makeSetupInput($dirBad, $serverUrl, $key, 'st-i-bad', 'st-a-bad', $domain, 'b1-studio-bad', true);
        $rBad = $setup->run($inBad, null, false);
        self::assertFalse($rBad->ok);
        self::assertSame('base_manifest_mismatch', $rBad->errorCode);

        // 3. Positive: valid studio build with allowStudio=true verifies both chains and succeeds
        $store->resetSchema();
        $store->seedLicense('lic-studio-1', $key, $this->product, $this->profile, $domain, ['b1']);
        $store->seedRelease('b1', $this->product, $this->profile, null, $relB1['artifactDigest'], $relB1['archivePath'], $relB1['manifestEnvelope'], null, $relB1['fileInventory']);
        $store->seedRelease('b1-studio-1', $this->product, $this->profile, 'b1', $relB1Studio['artifactDigest'], $relB1Studio['archivePath'], $relB1Studio['manifestEnvelope'], $relB1['manifestEnvelope'], $relB1Studio['fileInventory']);
        $dirOk = $this->tempRoot.'/studio-ok';
        mkdir($dirOk, 0700, true);
        $inOk = $this->makeSetupInput($dirOk, $serverUrl, $key, 'st-i-ok', 'st-a-ok', $domain, 'b1-studio-1', true);
        $rOk = $setup->run($inOk, null, true);
        self::assertTrue($rOk->ok, $rOk->message);
        self::assertSame('handed_off', $rOk->stage);
        self::assertFileExists($dirOk.'/private/verified/base-manifest.json');
    }

    public function testArchiveAndStagingNegativesRollbackOnlyIncompleteTreeAndPreserveEntitlement(): void
    {
        $keyring = PublisherKeyring::generate(1, 'stage');
        $envVerifier = new EnvelopeVerifier($keyring->trustRoots());
        $relVerifier = new ReleaseVerifier($envVerifier);
        $recVerifier = new ReceiptVerifier();
        $artVerifier = new ArtifactVerifier();
        $staging = new StagingTree();
        $privateState = new PrivateState();

        $loc = new InstallLocation($this->tempRoot.'/stage-neg');
        mkdir($loc->rootDir, 0700, true);

        // T05-R1-16: Real cryptographically signed entitlement.v1 receipt verified before & after every negative staging probe!
        $entKey = $keyring->keyForRole('entitlement');
        $savedReceipt = $keyring->signEnvelope('entitlement', [
            'format' => 'entitlement.v1',
            'issuer' => $entKey['issuer'],
            'kid' => $entKey['kid'],
            'sequence' => 1,
            'receiptId' => 'r-i-st-1',
            'installationId' => 'i-st',
            'licenseRef' => 'lic-stage-neg',
            'product' => $this->product,
            'profile' => $this->profile,
            'domain' => 'site.example.test',
            'issuedAt' => '2026-12-17T00:00:00Z',
            'runGrant' => 'perpetual',
            'updatesUntil' => '2027-12-31T23:59:59Z',
            'grantedReleases' => ['b1'],
            'addons' => [],
            'mode' => 'active',
        ]);
        $stageIdentity = new InstallationIdentity('i-st', $this->product, $this->profile, 'site.example.test', $entKey['issuer']);
        $verifiedSavedReceipt = $recVerifier->verify($envVerifier->verify($savedReceipt, VerificationPurpose::Entitlement), $stageIdentity);
        $privateState->persistVerifiedArtifact($loc, 'receipt.json', $savedReceipt);
        $baseState = new LocalState('i-st', 'a-st', 'op-st', 'b1', null, hash('sha256', 'intent'), $verifiedSavedReceipt->envelopeDigest, [], null, 'activated', 1, null, null, true);
        $privateState->persist($loc, $baseState);

        $platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'];
        $now = new DateTimeImmutable('2026-12-17T00:00:00Z');

        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/good-rel', 'b1', $this->product, $this->profile, 1);
        $manifest = $relVerifier->verify(
            $envVerifier->verify($rel['manifestEnvelope'], VerificationPurpose::Release),
            new ReleaseExpectation($this->product, $this->profile, $platform, $now),
        );

        // 1. Truncated / corrupted archive -> archive_size_mismatch & archive_digest_mismatch
        $truncPath = $this->tempRoot.'/truncated.zip';
        file_put_contents($truncPath, substr((string) file_get_contents($rel['archivePath']), 0, 20));
        $this->assertBootstrapExceptionCode(
            'archive_size_mismatch',
            static fn () => $artVerifier->verify($manifest, new DownloadResult($truncPath, 20, hash_file('sha256', $truncPath), 'ref')),
        );

        $flippedBytes = (string) file_get_contents($rel['archivePath']);
        $flippedBytes[0] = chr(ord($flippedBytes[0]) ^ 1);
        $flippedPath = $this->tempRoot.'/flipped.zip';
        file_put_contents($flippedPath, $flippedBytes);
        $this->assertBootstrapExceptionCode(
            'archive_digest_mismatch',
            static fn () => $artVerifier->verify($manifest, new DownloadResult($flippedPath, strlen($flippedBytes), hash('sha256', $flippedBytes), 'ref')),
        );

        // Helper to run negative zip through StagingTree and assert incomplete attempt dir removed while verified receipt/state preserved!
        $assertStagingRejects = function (string $attemptId, string $zipPath, int $expandedSize, string $expectedCode, ?array $inventory = null, ?string $manifestOverride = null) use ($keyring, $envVerifier, $relVerifier, $recVerifier, $stageIdentity, $artVerifier, $staging, $loc, $platform, $now, $privateState, $savedReceipt): void {
            $zipDigest = (string) hash_file('sha256', $zipPath);
            $zipSize = (int) filesize($zipPath);
            if ($manifestOverride !== null) {
                $manEnv = $manifestOverride;
            } else {
                $key = $keyring->keyForRole('release');
                $manEnv = $keyring->signEnvelope('release', [
                    'format' => 'release.v1',
                    'issuer' => $key['issuer'],
                    'kid' => $key['kid'],
                    'product' => $this->product,
                    'profile' => $this->profile,
                    'releaseId' => 'b-neg-'.$attemptId,
                    'sequence' => 1,
                    'sourceCommit' => sha1('neg'),
                    'packageSetDigest' => hash('sha256', 'p'),
                    'composerLockDigest' => hash('sha256', 'c'),
                    'pnpmLockDigest' => hash('sha256', 'n'),
                    'assetsDigest' => hash('sha256', 'a'),
                    'registryDigest' => hash('sha256', 'r'),
                    'schemaPlanDigest' => hash('sha256', 's'),
                    'platform' => $platform,
                    'readRange' => [1, 2],
                    'writeRange' => [1, 2],
                    'artifactDigest' => $zipDigest,
                    'size' => $zipSize,
                    'expandedSize' => $expandedSize,
                    'expiresAt' => '2027-12-31T23:59:59Z',
                ]);
            }
            $man = $relVerifier->verify(
                $envVerifier->verify($manEnv, VerificationPurpose::Release),
                new ReleaseExpectation($this->product, $this->profile, $platform, $now),
            );
            $verArch = $artVerifier->verify($man, new DownloadResult($zipPath, $zipSize, $zipDigest, 'ref'));

            $this->assertBootstrapExceptionCode(
                $expectedCode,
                static fn () => $staging->prepare($verArch, $man, $loc, $attemptId, $inventory, true),
            );

            // B · Возврат: incomplete staging attempt removed, signed receipt & private state preserved and still verifiable!
            self::assertDirectoryDoesNotExist($loc->stagingDir.'/'.$attemptId);
            $persistedReceipt = $privateState->loadVerifiedArtifact($loc, 'receipt.json');
            self::assertSame($savedReceipt, $persistedReceipt);
            $reverified = $recVerifier->verify($envVerifier->verify((string) $persistedReceipt, VerificationPurpose::Entitlement), $stageIdentity);
            self::assertSame('r-i-st-1', $reverified->receiptId);
            self::assertNotNull($privateState->load($loc));
        };

        // 2. Path traversal (../escape.php)
        $zipTrav = $this->createCustomZip($this->tempRoot.'/trav.zip', ['../escape.php' => '<?php exit;']);
        $assertStagingRejects('trav', $zipTrav, 11, 'archive_path_traversal');

        // 3. Symlink entry in ZIP
        $zipSym = $this->tempRoot.'/sym.zip';
        $z = new ZipArchive();
        $z->open($zipSym, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('link.php', '/etc/passwd');
        $z->setExternalAttributesName('link.php', ZipArchive::OPSYS_UNIX, (0120777 << 16));
        $z->close();
        $assertStagingRejects('sym', $zipSym, 11, 'archive_forbidden_entry_type');

        // 4. Duplicate normalized path
        $zipDup = $this->createCustomZip($this->tempRoot.'/dup.zip', ['App/File.php' => 'a', 'app/file.php' => 'b']);
        $assertStagingRejects('dup', $zipDup, 2, 'archive_duplicate_path');

        // 5. Forbidden .env file in release archive
        $zipEnv = $this->createCustomZip($this->tempRoot.'/env.zip', ['.env' => 'APP_KEY=bad', 'artisan' => 'x', 'vendor/autoload.php' => 'y']);
        $assertStagingRejects('env', $zipEnv, 13, 'archive_forbidden_file');

        // 6. Multiple vendor/autoload.php trees
        $zipMultiVendor = $this->createCustomZip($this->tempRoot.'/mv.zip', [
            'artisan' => 'a',
            'vendor/autoload.php' => 'b',
            'nested/vendor/autoload.php' => 'c',
        ]);
        $assertStagingRejects('mv', $zipMultiVendor, 3, 'multiple_vendor_trees');

        // 7. Fixture-only marker archive from plan/examples/installer/releases/artifacts.json rejected as product!
        $artifactsJson = CanonicalJson::decodeStrict((string) file_get_contents($this->examplesDir.'/releases/artifacts.json'));
        $fixtureZip = $this->tempRoot.'/fixture-b1.zip';
        file_put_contents($fixtureZip, base64_decode($artifactsJson['b1']['zipB64'], true));
        $assertStagingRejects('fixture', $fixtureZip, strlen($artifactsJson['b1']['marker']), 'incomplete_release_tree');

        // 8. Extra unexpected PHP file & modified file hash checked separately
        $relExtra = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/extra-rel', 'b1-extra', $this->product, $this->profile, 1, false, null, null, ['app/Backdoor.php' => '<?php // extra']);
        $assertStagingRejects('extra-php', $relExtra['archivePath'], $relExtra['expandedSize'], 'extra_php_file', $rel['fileInventory'], $relExtra['manifestEnvelope']);

        $tamperedInventory = $rel['fileInventory'];
        $tamperedInventory['artisan'] = str_repeat('0', 64);
        $assertStagingRejects('bad-hash', $rel['archivePath'], $rel['expandedSize'], 'tree_file_digest_mismatch', $tamperedInventory, $rel['manifestEnvelope']);

        // 9. Valid staging succeeds, and attempting to REUSE the same attemptId fails with staging_attempt_reuse_forbidden
        $verGood = $artVerifier->verify($manifest, new DownloadResult($rel['archivePath'], $rel['size'], $rel['artifactDigest'], 'ref'));
        $tree = $staging->prepare($verGood, $manifest, $loc, 'good-1', $rel['fileInventory'], true);
        self::assertDirectoryExists($tree->treeDir);
        $this->assertBootstrapExceptionCode(
            'staging_attempt_reuse_forbidden',
            static fn () => $staging->prepare($verGood, $manifest, $loc, 'good-1', $rel['fileInventory'], true),
        );

        // 10. SharedConfiguration crash recovery, T05-R1-04 drift immutability & halt on lost used app.key
        $shared = new SharedConfiguration($privateState);
        $input = $this->makeSetupInput($loc->rootDir, 'http://127.0.0.1:1', 'KEY-CFG', 'i-st', 'a-st');
        $cfg1 = $shared->ensure($input, $baseState, $loc);
        self::assertTrue($cfg1->createdNewKey);
        $rawKey1 = trim((string) file_get_contents($cfg1->appKeyPath));

        // Simulate crash before persisting fingerprint to LocalState -> next call reuses exact same key!
        $cfgCrashResume = $shared->ensure($input, $baseState, $loc);
        self::assertFalse($cfgCrashResume->createdNewKey);
        self::assertSame($cfg1->appKeyFingerprint, $cfgCrashResume->appKeyFingerprint);
        self::assertSame($rawKey1, trim((string) file_get_contents($cfg1->appKeyPath)));

        // T05-R1-04: Configuration drift refusal MUST leave BOTH installation.json AND db-credentials.json untouched!
        $stateWithKey = $baseState->with(appKeyFingerprint: $cfg1->appKeyFingerprint, configDigest: $cfg1->configDigest);
        $configHashBefore = (string) hash_file('sha256', $loc->sharedConfigPath());
        $dbCredsHashBefore = (string) hash_file('sha256', $loc->dbCredentialsPath());
        $adminHashBefore = (string) hash_file('sha256', $loc->adminBootstrapPath());

        $driftedInput = new SetupInput(
            installationId: $input->installationId,
            activationId: $input->activationId,
            operationId: $input->operationId,
            profile: $input->profile,
            product: $input->product,
            domain: $input->domain,
            desiredRelease: $input->desiredRelease,
            testMode: $input->testMode,
            location: $input->location,
            appDb: new DatabaseConnectionSpec('drifted-host.invalid', 5439, 'drifted_db', 'drifted_user', 'DRIFTED-PASS', 'app-m1'),
            controlDb: $input->controlDb,
            activationKey: $input->activationKey,
            adminEmail: $input->adminEmail,
            adminPassword: $input->adminPassword,
            issuerBaseUrl: $input->issuerBaseUrl,
            catalogBaseUrl: $input->catalogBaseUrl,
        );
        $this->assertBootstrapExceptionCode(
            'configuration_drift_detected',
            static fn () => $shared->ensure($driftedInput, $stateWithKey, $loc),
        );
        self::assertSame($configHashBefore, (string) hash_file('sha256', $loc->sharedConfigPath()), 'installation.json must remain unchanged on drift refusal.');
        self::assertSame($dbCredsHashBefore, (string) hash_file('sha256', $loc->dbCredentialsPath()), 'db-credentials.json must remain unchanged on drift refusal.');
        self::assertSame($adminHashBefore, (string) hash_file('sha256', $loc->adminBootstrapPath()), 'admin-bootstrap.json must remain unchanged on drift refusal.');

        // Once fingerprint IS recorded in state, losing app.key MUST HALT (never silently rotate!)
        unlink($cfg1->appKeyPath);
        $this->assertBootstrapExceptionCode(
            'app_key_lost_or_changed',
            static fn () => $shared->ensure($input, $stateWithKey, $loc),
        );
        self::assertFileDoesNotExist($cfg1->appKeyPath);
    }

    public function testExpiredDeliveryRenewsWithoutSecondActivation(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'exp');
        $key = 'KEY-EXPIRED-DLV-4455';
        $domain = 'exp.example.test';
        $store->seedLicense('lic-exp', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/exp-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);

        // Start issuer issuing ALREADY-EXPIRED deliveries (ttl = -10s)
        $expiredServerUrl = $this->startIssuerServer($keyring, -10);
        $targetDir = $this->tempRoot.'/exp-target';
        mkdir($targetDir, 0700, true);
        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));
        $opId = '019bf6ad-1656-7a8a-838b-5caf55918202';

        $in1 = $this->makeSetupInput($targetDir, $expiredServerUrl, $key, 'i-exp-1', 'a-exp-1', $domain, 'b1', false, $opId);
        $res1 = $setup->run($in1, null, false);
        self::assertFalse($res1->ok);
        self::assertSame('renew_delivery', $res1->errorCode);
        self::assertSame(1, $store->countActivations());
        self::assertSame(1, $store->countDeliveries());
        self::assertFileExists($targetDir.'/private/verified/receipt.json');

        // T05-R1-05: Unwritable staging (0500) MUST fail BEFORE requesting a new delivery grant (UID-independent!)
        $freshServerUrl = $this->startIssuerServer($keyring, 600);
        $stagingDir = $targetDir.'/private/staging';
        if (! is_dir($stagingDir)) {
            mkdir($stagingDir, 0700, true);
        }
        chmod($stagingDir, 0500);
        try {
            $inBlocked = $this->makeSetupInput($targetDir, $freshServerUrl, $key, 'i-exp-1', 'a-exp-1', $domain, 'b1', false, $opId);
            $resBlocked = $setup->run($inBlocked, null, false);
            self::assertFalse($resBlocked->ok, 'Read-only 0500 staging directory must unconditionally fail regardless of UID.');
            self::assertSame('staging_not_writable', $resBlocked->errorCode);
            self::assertSame(0, $resBlocked->diagnostics['deliveryGrants'], 'No delivery grant may be requested while staging is unwritable.');
            self::assertSame(1, $store->countActivations(), 'Directory unavailability must NOT re-consume activation key.');
            self::assertSame(1, $store->countDeliveries(), 'Unwritable staging must NOT consume an extra delivery grant.');
        } finally {
            chmod($stagingDir, 0700);
        }

        // Restore permissions and retry: completes cleanly with exactly 1 activation & 2 deliveries total!
        $in2 = $this->makeSetupInput($targetDir, $freshServerUrl, $key, 'i-exp-1', 'a-exp-1', $domain, 'b1', false, $opId);
        $res2 = $setup->run($in2, null, true);
        self::assertTrue($res2->ok, $res2->message);
        self::assertSame(0, $res2->diagnostics['activationCalls']);
        self::assertSame(0, $res2->diagnostics['lookupCalls']);
        self::assertSame(1, $store->countActivations(), 'Renewing expired delivery must NOT consume a second activation.');
        self::assertSame(2, $store->countDeliveries(), 'Exactly 2 deliveries total (1 expired + 1 renewed after staging restored).');
    }

    public function testInvalidActivationKeyOnStandaloneCliLeavesSiteClosedAndZeroSecretsLeaked(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'badkey');
        $domain = 'badkey.example.test';
        $store->seedLicense('lic-real', 'REAL-VALID-KEY-1111', $this->product, $this->profile, $domain, ['b1']);
        $serverUrl = $this->startIssuerServer($keyring);

        $emptyDir = $this->tempRoot.'/badkey-empty';
        mkdir($emptyDir, 0700, true);
        (new BuildSetup())->build(SetupSources::discover($this->repoRoot), $keyring->trustRoots(), $emptyDir.'/flex-setup.php');

        $wrongKeyCanary = 'WRONG-CANARY-KEY-998877';
        $payload = [
            'installationId' => 'i-bk-1',
            'activationId' => 'a-bk-1',
            'operationId' => '019bf6ad-1656-7a8a-838b-5caf55918303',
            'profile' => $this->profile,
            'product' => $this->product,
            'domain' => $domain,
            'targetDir' => $emptyDir,
            'desiredRelease' => 'b1',
            'issuerBaseUrl' => $serverUrl,
            'catalogBaseUrl' => $serverUrl,
            'testMode' => true,
            'activationKey' => $wrongKeyCanary,
            'appDb' => [
                'host' => $this->pgAppHost,
                'port' => $this->pgAppPort,
                'database' => $this->pgAppDb,
                'username' => $this->pgAppUser,
                'password' => $this->pgAppPass,
                'marker' => 'app-bk-01',
            ],
            'controlDb' => [
                'host' => $this->pgCtrlHost,
                'port' => $this->pgCtrlPort,
                'database' => $this->pgCtrlDb,
                'username' => $this->pgCtrlUser,
                'password' => $this->pgCtrlPass,
                'marker' => 'ctrl-bk-01',
            ],
            'adminEmail' => 'admin@'.$domain,
            'adminPassword' => 'Admin-BadKey-Pass-1234!',
        ];

        $run = $this->runCommand(
            [PHP_BINARY, 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain='.$domain],
            $emptyDir,
            CanonicalJson::encode($payload),
        );
        self::assertSame(1, $run['exitCode']);
        $out = CanonicalJson::decodeStrict(trim($run['stdout']));
        self::assertFalse($out['ok']);
        self::assertSame('invalid_activation_key', $out['errorCode']);
        self::assertFalse($out['autoloadLoadedBeforeHandoff']);
        self::assertFalse(file_exists($emptyDir.'/current'));
        self::assertSame(0, $store->countActivations());

        // Zero secrets leaked in stdout, stderr, setup.log, state.json, or publisher audit log
        $blobs = [
            $run['stdout'],
            $run['stderr'],
            (string) @file_get_contents($emptyDir.'/private/state.json'),
            (string) @file_get_contents($emptyDir.'/private/setup.log'),
            CanonicalJson::encode($store->allAuditEvents()),
        ];
        foreach ($blobs as $blob) {
            self::assertStringNotContainsString($wrongKeyCanary, $blob);
            self::assertStringNotContainsString('Admin-BadKey-Pass-1234!', $blob);
        }
    }

    public function testDirectoryUnavailabilityFaultDoesNotReconsumeActivationKey(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'unavail');
        $key = 'KEY-UNAVAIL-3322';
        $domain = 'unavail.example.test';
        $store->seedLicense('lic-unavail', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/unavail-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);

        $serverUrl = $this->startIssuerServer($keyring, 600);
        $targetDir = $this->tempRoot.'/unavail-target';
        mkdir($targetDir, 0700, true);
        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));
        $opId = '019bf6ad-1656-7a8a-838b-5caf55918404';
        $in = $this->makeSetupInput($targetDir, $serverUrl, $key, 'i-un-1', 'a-un-1', $domain, 'b1', false, $opId);

        // Simulate transient directory unavailability right after activation persists
        $res1 = $setup->run($in, static function (string $point): void {
            if ($point === 'after_activated') {
                throw new BootstrapException('staging', 'staging_dir_unavailable', 'Transient staging directory unavailability.', 'restore_directory_and_retry');
            }
        }, false);
        self::assertFalse($res1->ok);
        self::assertSame('staging_dir_unavailable', $res1->errorCode);
        self::assertSame(1, $store->countActivations());

        // Restore availability and retry: completes with ZERO additional activations!
        $res2 = $setup->run($in, null, true);
        self::assertTrue($res2->ok, $res2->message);
        self::assertSame(0, $res2->diagnostics['activationCalls']);
        self::assertSame(1, $store->countActivations());
    }

    public function testN03CloneDetectionAndCopyToDifferentEnvironment(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'n03');
        $key = 'KEY-N03-CLONE-6677';
        $domain = 'n03.example.test';
        $store->seedLicense('lic-n03', $key, $this->product, $this->profile, $domain, ['b1']);

        $serverUrl = $this->startIssuerServer($keyring);
        $transport = new \FlexCMS\Delivery\Bootstrap\HttpTransport();
        $client = new \FlexCMS\Delivery\Bootstrap\ActivationClient($serverUrl, $transport);

        $kp1 = sodium_crypto_sign_keypair();
        $pub1 = base64_encode(sodium_crypto_sign_publickey($kp1));
        $sec1 = base64_encode(sodium_crypto_sign_secretkey($kp1));

        $kp2 = sodium_crypto_sign_keypair();
        $pub2 = base64_encode(sodium_crypto_sign_publickey($kp2));
        $sec2 = base64_encode(sodium_crypto_sign_secretkey($kp2));

        $hDb1 = hash('sha256', 'intent-db1');
        $hDb2 = hash('sha256', 'intent-db2');

        $proof1 = new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i1-n03', $pub1, $sec1, $hDb1, null);
        $reqBase = new \FlexCMS\Delivery\Bootstrap\Data\ActivationRequest('a1-n03', 'i1-n03', $this->product, $this->profile, $domain, $hDb1);

        // Initial activation
        $init = $client->activate($reqBase, $proof1);
        self::assertSame(201, $init->httpStatus);
        self::assertSame('activated', $init->outcomeCode);

        // N03 Row 1: Crash around POST (pk-i1, h-db1, empty) -> 200 retry_idempotent
        $row1 = $client->lookup('a1-n03', $proof1, $domain);
        self::assertTrue($row1->found);
        self::assertSame(200, $row1->httpStatus);
        self::assertSame('retry_idempotent', $row1->outcomeCode);

        // N03 Row 2: Crash after Stage 1 DB commit (pk-i1, h-db1, tok-9a) -> 200 retry_confirmed
        $proofTok9a = new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i1-n03', $pub1, $sec1, $hDb1, 'tok-9a');
        $row2 = $client->lookup('a1-n03', $proofTok9a, $domain);
        self::assertTrue($row2->found);
        self::assertSame(200, $row2->httpStatus);
        self::assertSame('retry_confirmed', $row2->outcomeCode);

        // N03 Row 3: Clone without original keypair (pk-i2 foreign, h-db1, empty) -> 409 clone_key_mismatch
        $proofForeignKey = new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i1-n03', $pub2, $sec2, $hDb1, null);
        $this->assertBootstrapExceptionCode(
            'clone_key_mismatch',
            static fn () => $client->lookup('a1-n03', $proofForeignKey, $domain),
            409,
        );

        // N03 Row 4: Clone copied onto new DB (pk-i1, h-db2 different, empty) -> 409 clone_db_mismatch
        $proofNewDb = new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i1-n03', $pub1, $sec1, $hDb2, null);
        $this->assertBootstrapExceptionCode(
            'clone_db_mismatch',
            static fn () => $client->lookup('a1-n03', $proofNewDb, $domain),
            409,
        );

        // N03 Row 5: Snapshot before Stage 1 with competing commit token (pk-i1, h-db1, tok-7c != tok-9a) -> 409 clone_split_brain
        $proofSplitBrain = new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i1-n03', $pub1, $sec1, $hDb1, 'tok-7c');
        $this->assertBootstrapExceptionCode(
            'clone_split_brain',
            static fn () => $client->lookup('a1-n03', $proofSplitBrain, $domain),
            409,
        );

        // Still exactly 1 activation in publisher DB
        self::assertSame(1, $store->countActivations());
    }

    /**
     * T05-R1-13: EmergencySwitch derives VerifiedFallback strictly from real verified release tree,
     * real signed manifest, and real compatibility proof; refuses missing/tampered/incompatible evidence
     * while preserving current symlink unchanged.
     */
    public function testEmergencySwitchAtomicRollbackAndIncompleteProofRefusal(): void
    {
        $keyring = PublisherKeyring::generate(1, 'emg');
        $roots = $keyring->trustRoots();
        $envVerifier = new EnvelopeVerifier($roots);
        $relVerifier = new ReleaseVerifier($envVerifier);
        $artVerifier = new ArtifactVerifier();
        $staging = new StagingTree();
        $platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'];
        $now = new DateTimeImmutable('2026-12-17T00:00:00Z');

        $root = $this->tempRoot.'/emg';
        $loc = new InstallLocation($root);
        mkdir($loc->releasesDir, 0700, true);
        mkdir($loc->verifiedDir(), 0700, true);

        // Build & stage REAL verified release b1 and release b2
        $relB1 = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/emg-src', 'b1', $this->product, $this->profile, 1);
        $manB1 = $relVerifier->verify($envVerifier->verify($relB1['manifestEnvelope'], VerificationPurpose::Release), new ReleaseExpectation($this->product, $this->profile, $platform, $now, false, [], null, null, false, 'b1'));
        $archB1 = $artVerifier->verify($manB1, new DownloadResult($relB1['archivePath'], $relB1['size'], $relB1['artifactDigest'], 'ref-b1'));
        $treeB1 = $staging->prepare($archB1, $manB1, $loc, 'emg-b1', $relB1['fileInventory'], true);
        $b1 = $loc->releasesDir.'/b1';
        rename($treeB1->treeDir, $b1);

        $b2 = $loc->releasesDir.'/b2';
        mkdir($b2, 0700, true);

        $b1ManifestPath = $loc->verifiedDir().'/b1-manifest.json';
        file_put_contents($b1ManifestPath, $relB1['manifestEnvelope']);

        $compatProofPath = $loc->verifiedDir().'/b1-compat.json';
        file_put_contents($compatProofPath, CanonicalJson::encode([
            'targetRelease' => 'b1',
            'manifestDigest' => $manB1->envelopeDigest,
            'treeDigest' => $treeB1->treeDigest,
            'compatibleSchemaVersion' => 2,
            'writeBarrierVerified' => true,
        ]));

        $current = $root.'/current';
        symlink($b1, $current);
        $beforeTarget = readlink($current);

        // Simulate upgrade to broken b2 (dirty != before)
        unlink($current);
        symlink($b2, $current);
        self::assertNotSame($beforeTarget, readlink($current));

        $lockService = new ReleaseLock();
        $lock = $lockService->acquire($loc, 'op-emg');
        $switcher = new EmergencySwitch($lockService, $roots);

        try {
            // Negative 1: missing manifest evidence -> pointer unchanged
            $this->assertBootstrapExceptionCode(
                'fallback_manifest_missing',
                static fn () => $switcher->prepareFallback($current, $b1, $loc->verifiedDir().'/missing.json', $compatProofPath, $b2, null, $now),
            );
            self::assertSame($b2, readlink($current));

            // Negative 2: incomplete proof (writeBarrierVerified = false) -> pointer unchanged
            $badBarrierPath = $loc->verifiedDir().'/b1-compat-false.json';
            file_put_contents($badBarrierPath, CanonicalJson::encode([
                'targetRelease' => 'b1',
                'manifestDigest' => $manB1->envelopeDigest,
                'treeDigest' => $treeB1->treeDigest,
                'compatibleSchemaVersion' => 2,
                'writeBarrierVerified' => false,
            ]));
            $this->assertBootstrapExceptionCode(
                'incomplete_fallback_proof',
                static fn () => $switcher->prepareFallback($current, $b1, $b1ManifestPath, $badBarrierPath, $b2, null, $now),
            );
            self::assertSame($b2, readlink($current));

            // Negative 3: incompatible schema version outside manifest read/write range [1,2] -> pointer unchanged
            $badSchemaPath = $loc->verifiedDir().'/b1-compat-schema.json';
            file_put_contents($badSchemaPath, CanonicalJson::encode([
                'targetRelease' => 'b1',
                'manifestDigest' => $manB1->envelopeDigest,
                'treeDigest' => $treeB1->treeDigest,
                'compatibleSchemaVersion' => 99,
                'writeBarrierVerified' => true,
            ]));
            $this->assertBootstrapExceptionCode(
                'incompatible_fallback_schema',
                static fn () => $switcher->prepareFallback($current, $b1, $b1ManifestPath, $badSchemaPath, $b2, null, $now),
            );
            self::assertSame($b2, readlink($current));

            // Negative 4: tampered file inside b1 release tree -> rejected, pointer unchanged
            $origArtisan = (string) file_get_contents($b1.'/artisan');
            file_put_contents($b1.'/artisan', $origArtisan.' ');
            try {
                $this->assertBootstrapExceptionCode(
                    'tree_expanded_size_mismatch',
                    static fn () => $switcher->prepareFallback($current, $b1, $b1ManifestPath, $compatProofPath, $b2, null, $now),
                );
                self::assertSame($b2, readlink($current));
            } finally {
                file_put_contents($b1.'/artisan', $origArtisan);
            }

            // Negative 5: unexpected current pointer -> pointer unchanged
            $fallbackWrongTarget = $switcher->prepareFallback($current, $b1, $b1ManifestPath, $compatProofPath, $b1, null, $now);
            $this->assertBootstrapExceptionCode(
                'unexpected_current_target',
                static fn () => $switcher->restore($fallbackWrongTarget, $lock, null, $now),
            );
            self::assertSame($b2, readlink($current));

            // Positive: real verified b1 tree + signed manifest + compatibility proof -> atomically switches back to b1 (after == before)
            $verifiedFallback = $switcher->prepareFallback($current, $b1, $b1ManifestPath, $compatProofPath, $b2, null, $now);
            $res = $switcher->restore($verifiedFallback, $lock, null, $now);
            self::assertTrue($res->switched);
            self::assertSame('b1', $res->releaseId);
            self::assertSame(realpath($beforeTarget), realpath((string) readlink($current)));
        } finally {
            $lockService->release($lock);
        }
    }

    /**
     * T05-R1-02: Blank/omitted IDs (dialogue & stdin) generate IDs once under lock,
     * recover saved IDs + GET lookup after dropped POST, and halt if state.json disappears
     * while previous operation evidence exists.
     */
    public function testOmittedIdsResumeAfterDroppedPostAndMissingStateWithEvidenceHalts(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'auto-id');
        $key = 'KEY-AUTO-ID-5511';
        $domain = 'autoid.example.test';
        $store->seedLicense('lic-autoid', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/autoid-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);
        $serverUrl = $this->startIssuerServer($keyring, 600);

        $targetDir = $this->tempRoot.'/autoid-target';
        mkdir($targetDir, 0700, true);
        $reader = new Input();
        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));

        // 1. First run via stdin WITHOUT installationId/activationId/operationId + dropped response after PG commit
        $payloadNoIds = [
            'profile' => $this->profile,
            'product' => $this->product,
            'domain' => $domain,
            'targetDir' => $targetDir,
            'desiredRelease' => 'b1',
            'issuerBaseUrl' => $serverUrl,
            'catalogBaseUrl' => $serverUrl,
            'testMode' => true,
            'activationKey' => $key,
            'appDb' => [
                'host' => $this->pgAppHost,
                'port' => $this->pgAppPort,
                'database' => $this->pgAppDb,
                'username' => $this->pgAppUser,
                'password' => $this->pgAppPass,
                'marker' => 'app-auto-01',
            ],
            'controlDb' => [
                'host' => $this->pgCtrlHost,
                'port' => $this->pgCtrlPort,
                'database' => $this->pgCtrlDb,
                'username' => $this->pgCtrlUser,
                'password' => $this->pgCtrlPass,
                'marker' => 'ctrl-auto-01',
            ],
            'adminEmail' => 'admin@'.$domain,
            'adminPassword' => 'Admin-AutoId-1234!',
            'dropAfterCommit' => true,
        ];

        $in1 = $reader->read([], InputStream::fromJsonStdin(CanonicalJson::encode($payloadNoIds)));
        self::assertNull($in1->installationId);
        self::assertNull($in1->activationId);
        self::assertNull($in1->operationId);

        $r1 = $setup->run($in1, null, false);
        self::assertFalse($r1->ok);
        self::assertSame('network_response_lost', $r1->errorCode);
        self::assertSame(1, $store->countActivations());
        $savedId = $r1->installationId;
        $savedActId = $r1->activationId;
        $savedOpId = $r1->operationId;
        self::assertNotSame('', $savedId);
        self::assertNotSame('', $savedActId);

        // 2. Repeat via interactive dialogue with BLANK optional IDs -> restores exact IDs, reconciles via GET (0 POST!)
        $in2 = $reader->read([], InputStream::fromInteractiveLines([
            $this->profile,
            $domain,
            $targetDir,
            'b1',
            $serverUrl,
            $serverUrl,
            'yes',
            $key,
            $this->pgAppHost,
            (string) $this->pgAppPort,
            $this->pgAppDb,
            $this->pgAppUser,
            $this->pgAppPass,
            'app-auto-01',
            $this->pgCtrlHost,
            (string) $this->pgCtrlPort,
            $this->pgCtrlDb,
            $this->pgCtrlUser,
            $this->pgCtrlPass,
            'ctrl-auto-01',
            'admin@'.$domain,
            'Admin-AutoId-1234!',
            '',
            '',
            '',
        ]));
        self::assertNull($in2->installationId);
        self::assertNull($in2->activationId);
        self::assertNull($in2->operationId);

        $r2 = $setup->run($in2, null, true);
        self::assertTrue($r2->ok, $r2->message);
        self::assertSame($savedId, $r2->installationId);
        self::assertSame($savedActId, $r2->activationId);
        self::assertSame($savedOpId, $r2->operationId);
        self::assertSame(0, $r2->diagnostics['activationCalls']);
        self::assertSame(1, $r2->diagnostics['lookupCalls']);
        self::assertSame(1, $store->countActivations());

        // 3. Negative: delete state.json while install.key/receipt/setup.log remain -> MUST HALT without POST!
        unlink($targetDir.'/private/state.json');
        $payloadNoDrop = $payloadNoIds;
        $payloadNoDrop['dropAfterCommit'] = false;
        $inLost = $reader->read([], InputStream::fromJsonStdin(CanonicalJson::encode($payloadNoDrop)));
        $rLost = $setup->run($inLost, null, false);
        self::assertFalse($rLost->ok);
        self::assertSame('state_missing_with_existing_evidence', $rLost->errorCode);
        self::assertSame(0, $rLost->diagnostics['activationCalls']);
        self::assertSame(1, $store->countActivations());
    }

    /**
     * T05-R1-03: Real PG environment verification (2 DBs on same cluster rejected,
     * physically copied activated tree pointed at swapped DB rejected with environment_db_mismatch
     * and 409 clone_db_mismatch at publisher, and C8 authorized transfer freezes old binding and
     * issues signed replacement at higher sequence while keeping 1 active binding).
     */
    public function testRealDbEnvironmentMismatchSameClusterAndC8AuthorizedTransfer(): void
    {
        // 1. Two databases on the SAME PostgreSQL cluster -> db_same_cluster
        $adminPdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=postgres', $this->pgAppHost, $this->pgAppPort),
            $this->pgAppUser,
            $this->pgAppPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $secondDb = 't05_samecluster_'.bin2hex(random_bytes(3));
        $cloneDb = 't05_clonedb_'.bin2hex(random_bytes(3));
        $adminPdo->exec("CREATE DATABASE \"{$secondDb}\"");
        $adminPdo->exec("CREATE DATABASE \"{$cloneDb}\"");

        try {
            $sameClusterInput = new SetupInput(
                installationId: 'i-sc',
                activationId: 'a-sc',
                operationId: '019bf6ad-1656-7a8a-838b-5caf55918901',
                profile: $this->profile,
                product: $this->product,
                domain: 'sc.example.test',
                desiredRelease: 'b1',
                testMode: true,
                location: new InstallLocation($this->tempRoot.'/sc-dir'),
                appDb: new DatabaseConnectionSpec($this->pgAppHost, $this->pgAppPort, $this->pgAppDb, $this->pgAppUser, $this->pgAppPass, 'app-sc-1'),
                controlDb: new DatabaseConnectionSpec($this->pgAppHost, $this->pgAppPort, $secondDb, $this->pgAppUser, $this->pgAppPass, 'ctrl-sc-2'),
                activationKey: 'KEY-SC',
                adminEmail: 'admin@sc.example.test',
                adminPassword: 'Admin-Password-1234!',
                issuerBaseUrl: 'http://127.0.0.1:1',
                catalogBaseUrl: 'http://127.0.0.1:1',
            );
            $scReport = (new Preflight(enforceNoAutoload: false))->inspect($sameClusterInput);
            self::assertFalse($scReport->passed);
            self::assertSame('db_same_cluster', $scReport->firstErrorCode);

            // 2. Real e2e copy of activated tree to a swapped app DB (same marker string!)
            $store = $this->freshIssuerStore();
            $keyring = PublisherKeyring::generate(1, 'envcopy');
            $key = 'KEY-ENVCOPY-7711';
            $domain = 'envcopy.example.test';
            $store->seedLicense('lic-envcopy', $key, $this->product, $this->profile, $domain, ['b1']);
            $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/envcopy-rel', 'b1', $this->product, $this->profile, 1);
            $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);
            $serverUrl = $this->startIssuerServer($keyring, 600);

            $origDir = $this->tempRoot.'/envcopy-orig';
            mkdir($origDir, 0700, true);
            $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));
            $opId = '019bf6ad-1656-7a8a-838b-5caf55918902';
            $inOrig = $this->makeSetupInput($origDir, $serverUrl, $key, 'i-copy-1', 'a-copy-1', $domain, 'b1', false, $opId);
            $resOrig = $setup->run($inOrig, null, true);
            self::assertTrue($resOrig->ok, $resOrig->message);
            self::assertSame(1, $store->countActiveActivations('lic-envcopy'));

            // Physically copy the entire activated directory to a new target and point at $cloneDb with IDENTICAL marker!
            $copyDir = $this->tempRoot.'/envcopy-clone';
            $this->copyDir($origDir, $copyDir);
            $inClone = new SetupInput(
                installationId: 'i-copy-1',
                activationId: 'a-copy-1',
                operationId: $opId,
                profile: $this->profile,
                product: $this->product,
                domain: $domain,
                desiredRelease: 'b1',
                testMode: true,
                location: new InstallLocation($copyDir),
                appDb: new DatabaseConnectionSpec($this->pgAppHost, $this->pgAppPort, $cloneDb, $this->pgAppUser, $this->pgAppPass, 'app-m1'),
                controlDb: new DatabaseConnectionSpec($this->pgCtrlHost, $this->pgCtrlPort, $this->pgCtrlDb, $this->pgCtrlUser, $this->pgCtrlPass, 'ctrl-m1'),
                activationKey: $key,
                adminEmail: 'admin@'.$domain,
                adminPassword: 'Admin-Password-1234!',
                issuerBaseUrl: $serverUrl,
                catalogBaseUrl: $serverUrl,
            );
            $resClone = $setup->run($inClone, null, true);
            self::assertFalse($resClone->ok);
            self::assertSame('environment_db_mismatch', $resClone->errorCode);
            self::assertFalse(file_exists($copyDir.'/current'));
            self::assertSame(1, $store->countActiveActivations('lic-envcopy'));

            // Also verify publisher rejects lookup with cloned DB fingerprint -> 409 clone_db_mismatch
            $kpData = CanonicalJson::decodeStrict((string) file_get_contents($copyDir.'/private/install.key'));
            $cloneEnvReport = (new Preflight(enforceNoAutoload: false))->inspect($inClone);
            $clonePubHash = Setup::computePublisherIntentHash($inClone->intentHash(), $cloneEnvReport->appDbIdentity, $cloneEnvReport->controlDbIdentity);
            $client = new \FlexCMS\Delivery\Bootstrap\ActivationClient($serverUrl, new \FlexCMS\Delivery\Bootstrap\HttpTransport());
            $this->assertBootstrapExceptionCode(
                'clone_db_mismatch',
                static fn () => $client->lookup('a-copy-1', new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i-copy-1', $kpData['publicKeyB64'], $kpData['secretKeyB64'], $clonePubHash, null), $domain),
                409,
            );

            // 3. C8 authorized transfer: freeze i-copy-1 (seq 1) and issue signed replacement for i-transfer-2 (seq 2)
            $actEndpoint = new \Tests\Support\Publisher\ActivationEndpoint($store, $keyring);
            $newKp = sodium_crypto_sign_keypair();
            $transfer = $actEndpoint->authorizeTransfer(
                licenseRef: 'lic-envcopy',
                newActivationId: 'a-transfer-2',
                newInstallationId: 'i-transfer-2',
                newDomain: $domain,
                newIntentHash: $clonePubHash,
                newInstallPubKey: base64_encode(sodium_crypto_sign_publickey($newKp)),
            );
            self::assertSame(2, $transfer['sequence']);
            self::assertSame(1, $store->countActiveActivations('lic-envcopy'), 'Only ONE active binding after C8 transfer.');

            // Old frozen activation cannot resume or request delivery anymore (409 activation_frozen)
            $origState = (new PrivateState())->load(new InstallLocation($origDir));
            self::assertNotNull($origState);
            $origPubHash = Setup::computePublisherIntentHash($origState->intentHash, $origState->appDbIdentity, $origState->controlDbIdentity);
            $this->assertBootstrapExceptionCode(
                'activation_frozen',
                static fn () => $client->lookup('a-copy-1', new \FlexCMS\Delivery\Bootstrap\Data\ActivationProof($key, 'i-copy-1', $kpData['publicKeyB64'], $kpData['secretKeyB64'], $origPubHash, null), $domain),
                409,
            );

            // New replacement receipt verifies cleanly at sequence 2 for i-transfer-2!
            $envVerifier = new EnvelopeVerifier($keyring->trustRoots());
            $recVerifier = new ReceiptVerifier();
            $newReceipt = $recVerifier->verify(
                $envVerifier->verify($transfer['receiptEnvelope'], VerificationPurpose::Entitlement),
                new InstallationIdentity('i-transfer-2', $this->product, $this->profile, $domain, 'issuer-test'),
            );
            self::assertSame(2, $newReceipt->sequence);
            self::assertSame('i-transfer-2', $newReceipt->installationId);
        } finally {
            $adminPdo->exec("DROP DATABASE IF EXISTS \"{$secondDb}\" WITH (FORCE)");
            $adminPdo->exec("DROP DATABASE IF EXISTS \"{$cloneDb}\" WITH (FORCE)");
        }
    }

    /**
     * T05-R1-06: Disk budget tied to T01 profile sizes BEFORE activation (>10 MiB but < profile budget fails)
     * and recalculated against verified manifest size + 2*expandedSize + reserve BEFORE delivery grant/download.
     */
    public function testDiskBudgetEnforcedBeforeActivationAndRecalculatedAfterManifest(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'disk');
        $key = 'KEY-DISK-BUDGET-1122';
        $domain = 'disk.example.test';
        $store->seedLicense('lic-disk', $key, $this->product, $this->profile, $domain, ['b1', 'b2-big']);

        // 1. Free disk = 50 MiB (> old 10 MiB threshold, < T01 CMS/Store profile budget ~185-199 MiB) -> rejected BEFORE activation!
        $fiftyMiB = 52_428_800;
        $preflight50 = new Preflight(
            enforceNoAutoload: false,
            diskFreeSpaceProvider: static fn (): float => (float) $fiftyMiB,
        );
        $dirSmall = $this->tempRoot.'/disk-small';
        mkdir($dirSmall, 0700, true);
        $inSmall = $this->makeSetupInput($dirSmall, 'http://127.0.0.1:1', $key, 'i-disk-1', 'a-disk-1', $domain, 'b1');
        $setupSmall = new Setup($keyring->trustRoots(), $preflight50);
        $resSmall = $setupSmall->run($inSmall, null, false);
        self::assertFalse($resSmall->ok);
        self::assertSame('preflight', $resSmall->stage);
        self::assertSame('insufficient_disk_space', $resSmall->errorCode);
        self::assertSame(0, $store->countActivations());

        // 2. Free disk = 250 MiB (> profile baseline), but signed manifest declares expandedSize = 150 MiB (needs > 332 MiB) -> rejected AFTER manifest, BEFORE delivery/download!
        $relBig = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/disk-rel',
            releaseId: 'b2-big',
            product: $this->product,
            profile: $this->profile,
            sequence: 2,
            expandedSizeOverride: 150_000_000,
        );
        $store->seedRelease('b2-big', $this->product, $this->profile, null, $relBig['artifactDigest'], $relBig['archivePath'], $relBig['manifestEnvelope'], null, $relBig['fileInventory']);
        $serverUrl = $this->startIssuerServer($keyring, 600);

        $twoFiftyMiB = 262_144_000;
        $preflight250 = new Preflight(
            enforceNoAutoload: false,
            diskFreeSpaceProvider: static fn (): float => (float) $twoFiftyMiB,
        );
        $dirBig = $this->tempRoot.'/disk-big';
        mkdir($dirBig, 0700, true);
        $inBig = $this->makeSetupInput($dirBig, $serverUrl, $key, 'i-disk-2', 'a-disk-2', $domain, 'b2-big');
        $setupBig = new Setup($keyring->trustRoots(), $preflight250);
        $resBig = $setupBig->run($inBig, null, false);
        self::assertFalse($resBig->ok);
        self::assertSame('verify_release', $resBig->stage);
        self::assertSame('insufficient_disk_space', $resBig->errorCode);
        self::assertSame(1, $store->countActivations());
        self::assertSame(0, $store->countDeliveries(), 'Manifest disk budget check must block BEFORE requesting delivery grant.');
    }

    /**
     * T05-R1-07: Injectable clock advances past delivery validUntil DURING download ->
     * fails immediately after download with renew_delivery, no extraction, no Stage 1, receipt preserved.
     */
    public function testDeliveryGrantExpiringDuringDownloadRejectsBeforeExtraction(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'clock');
        $key = 'KEY-CLOCK-EXP-3344';
        $domain = 'clock.example.test';
        $store->seedLicense('lic-clock', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/clock-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);
        $serverUrl = $this->startIssuerServer($keyring, 60); // 60s TTL from real clock

        $currentTime = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $clock = static function () use (&$currentTime): DateTimeImmutable {
            return $currentTime;
        };

        $targetDir = $this->tempRoot.'/clock-target';
        mkdir($targetDir, 0700, true);
        $setup = new Setup(
            trustRoots: $keyring->trustRoots(),
            preflight: new Preflight(enforceNoAutoload: false),
            clock: $clock,
        );
        $in = $this->makeSetupInput($targetDir, $serverUrl, $key, 'i-clk-1', 'a-clk-1', $domain, 'b1', false, '019bf6ad-1656-7a8a-838b-5caf55918707');

        // Advance injectable clock by +120 seconds right when download finishes (crossing validUntil!)
        $res = $setup->run($in, static function (string $point) use (&$currentTime): void {
            if ($point === 'after_download') {
                $currentTime = $currentTime->modify('+120 seconds');
            }
        }, true);

        self::assertFalse($res->ok);
        self::assertSame('renew_delivery', $res->errorCode);
        self::assertNull($res->verifiedTreePath, 'Archive must NOT be extracted when delivery expires during download.');
        self::assertNull($res->stageResult, 'Stage 1 must NOT be invoked.');
        self::assertFalse(file_exists($targetDir.'/current'));
        self::assertFileExists($targetDir.'/private/verified/receipt.json');
        self::assertSame(1, $store->countActivations());
        self::assertSame(1, $store->countDeliveries());

        // Reset clock back to valid window and resume -> renews delivery with 0 new activations!
        $currentTime = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $resRetry = $setup->run($in, null, true);
        self::assertTrue($resRetry->ok, $resRetry->message);
        self::assertSame(0, $resRetry->diagnostics['activationCalls']);
        self::assertSame(1, $store->countActivations());
        self::assertSame(2, $store->countDeliveries());
    }

    /**
     * T05-R1-08: Exact desiredRelease binding, real P5 migration & composition digests,
     * rejection of validly signed incomplete archive, and studio base immutability enforcement.
     */
    public function testReleaseCompositionDesiredReleaseMigrationAndStudioBaseImmutability(): void
    {
        $keyring = PublisherKeyring::generate(1, 'comp');
        $envVerifier = new EnvelopeVerifier($keyring->trustRoots());
        $relVerifier = new ReleaseVerifier($envVerifier);
        $artVerifier = new ArtifactVerifier();
        $staging = new StagingTree();
        $platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'];
        $now = new DateTimeImmutable('2026-12-17T00:00:00Z');
        $loc = new InstallLocation($this->tempRoot.'/comp-loc');
        mkdir($loc->rootDir, 0700, true);

        // 1. Validly signed release b1 presented when desiredRelease='b2' -> release_id_mismatch
        $relB1 = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/comp-rel', 'b1', $this->product, $this->profile, 1);
        self::assertArrayHasKey('database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php', $relB1['fileInventory']);
        $this->assertTrustExceptionCode(
            'release_id_mismatch',
            fn () => $relVerifier->verify(
                $envVerifier->verify($relB1['manifestEnvelope'], VerificationPurpose::Release),
                new ReleaseExpectation($this->product, $this->profile, $platform, $now, false, [], ['b1', 'b2'], null, false, 'b2'),
            ),
        );

        // 2. Validly signed archive missing P5 migration -> incomplete_release_tree
        $relNoMig = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/comp-rel',
            releaseId: 'b1-nomig',
            product: $this->product,
            profile: $this->profile,
            sequence: 1,
            extraFiles: ['database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php' => ''],
        );
        $manNoMig = $relVerifier->verify($envVerifier->verify($relNoMig['manifestEnvelope'], VerificationPurpose::Release), new ReleaseExpectation($this->product, $this->profile, $platform, $now));
        $archNoMig = $artVerifier->verify($manNoMig, new DownloadResult($relNoMig['archivePath'], $relNoMig['size'], $relNoMig['artifactDigest'], 'ref'));
        $this->assertBootstrapExceptionCode(
            'incomplete_release_tree',
            static fn () => $staging->prepare($archNoMig, $manNoMig, $loc, 'nomig', $relNoMig['fileInventory'], true),
        );

        // 3. Validly signed archive with mismatched schemaPlanDigest -> release_composition_mismatch
        $relBadDigest = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/comp-rel',
            releaseId: 'b1-baddig',
            product: $this->product,
            profile: $this->profile,
            sequence: 1,
            manifestSchemaPlanDigestOverride: str_repeat('b', 64),
        );
        $manBadDigest = $relVerifier->verify($envVerifier->verify($relBadDigest['manifestEnvelope'], VerificationPurpose::Release), new ReleaseExpectation($this->product, $this->profile, $platform, $now));
        $archBadDigest = $artVerifier->verify($manBadDigest, new DownloadResult($relBadDigest['archivePath'], $relBadDigest['size'], $relBadDigest['artifactDigest'], 'ref'));
        $this->assertBootstrapExceptionCode(
            'release_composition_mismatch',
            static fn () => $staging->prepare($archBadDigest, $manBadDigest, $loc, 'baddig', $relBadDigest['fileInventory'], true),
        );

        // 4. Studio build altering schemaPlanDigest -> studio_schema_plan_modified
        $b1Digest = hash('sha256', $relB1['manifestEnvelope']);
        $studioBadSchema = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/comp-rel',
            releaseId: 'b1-studio-badschema',
            product: $this->product,
            profile: $this->profile,
            sequence: 101,
            isStudio: true,
            baseReleaseId: 'b1',
            baseManifestDigest: $b1Digest,
            baseRelease: $relB1,
            manifestSchemaPlanDigestOverride: str_repeat('c', 64),
        );
        $this->assertTrustExceptionCode(
            'studio_schema_plan_modified',
            fn () => $relVerifier->verify(
                $envVerifier->verify($studioBadSchema['manifestEnvelope'], VerificationPurpose::StudioRelease),
                new ReleaseExpectation($this->product, $this->profile, $platform, $now, true, ['studio-test'], ['b1'], $relB1['manifestEnvelope'], false, 'b1-studio-badschema'),
            ),
        );

        // 5. Studio build tampering with pinned publisher file (artisan) -> studio_base_immutability_violated
        $studioTamperBase = TestReleasePackager::buildSignedRelease(
            keyring: $keyring,
            workDir: $this->tempRoot.'/comp-rel',
            releaseId: 'b1-studio-tamper',
            product: $this->product,
            profile: $this->profile,
            sequence: 102,
            isStudio: true,
            baseReleaseId: 'b1',
            baseManifestDigest: $b1Digest,
            extraFiles: ['artisan' => "<?php echo 'tampered';\n"],
            baseRelease: $relB1,
        );
        $manStudioTamper = $relVerifier->verify(
            $envVerifier->verify($studioTamperBase['manifestEnvelope'], VerificationPurpose::StudioRelease),
            new ReleaseExpectation($this->product, $this->profile, $platform, $now, true, ['studio-test'], ['b1'], $relB1['manifestEnvelope'], false, 'b1-studio-tamper'),
        );
        $archStudioTamper = $artVerifier->verify($manStudioTamper, new DownloadResult($studioTamperBase['archivePath'], $studioTamperBase['size'], $studioTamperBase['artifactDigest'], 'ref'));
        $this->assertBootstrapExceptionCode(
            'studio_base_immutability_violated',
            static fn () => $staging->prepare($archStudioTamper, $manStudioTamper, $loc, 'st-tamper', $studioTamperBase['fileInventory'], true),
        );
    }

    /**
     * T05-R1-09: Tampering or deleting a file in a confirmed staging tree fails verification on resume,
     * isolates ONLY the broken attempt directory while preserving receipt & state, and allows clean re-download
     * with 0 new activations.
     */
    public function testTamperedOrDeletedVerifiedTreeInvalidatesAttemptAndAllowsRedownload(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'tree');
        $key = 'KEY-TREE-TAMPER-2233';
        $domain = 'tree.example.test';
        $store->seedLicense('lic-tree', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/tree-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);
        $serverUrl = $this->startIssuerServer($keyring, 600);

        $targetDir = $this->tempRoot.'/tree-target';
        mkdir($targetDir, 0700, true);
        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));
        $in = $this->makeSetupInput($targetDir, $serverUrl, $key, 'i-tree-1', 'a-tree-1', $domain, 'b1', false, '019bf6ad-1656-7a8a-838b-5caf55918909');

        // 1. Complete Stage 0 (stop before Stage 1)
        $r1 = $setup->run($in, null, false);
        self::assertTrue($r1->ok, $r1->message);
        $treePath1 = (string) $r1->verifiedTreePath;
        $attemptDir1 = dirname($treePath1);
        self::assertDirectoryExists($treePath1);
        self::assertSame(1, $store->countActivations());

        // 2. Same-length 1-byte tamper of a verified file -> fails verification, isolates attemptDir1, preserves receipt & state!
        $planPath = $treePath1.'/bootstrap/registry.json';
        $origPlan = (string) file_get_contents($planPath);
        $tampered = $origPlan;
        $tampered[0] = $origPlan[0] === '{' ? ' ' : '{';
        file_put_contents($planPath, $tampered);

        $rTamper = $setup->run($in, null, true);
        self::assertFalse($rTamper->ok);
        self::assertContains($rTamper->errorCode, ['tree_file_digest_mismatch', 'release_composition_mismatch', 'verified_tree_digest_mismatch']);
        self::assertDirectoryDoesNotExist($attemptDir1, 'Broken staging attempt directory must be isolated/removed.');
        self::assertFileExists($targetDir.'/private/verified/receipt.json');
        self::assertFileExists($targetDir.'/private/state.json');

        // 3. Next retry re-downloads cleanly into a NEW attempt directory with ZERO new activations!
        $rRecover1 = $setup->run($in, null, false);
        self::assertTrue($rRecover1->ok, $rRecover1->message);
        self::assertSame(0, $rRecover1->diagnostics['activationCalls']);
        self::assertSame(1, $store->countActivations());
        $treePath2 = (string) $rRecover1->verifiedTreePath;
        self::assertNotSame($treePath1, $treePath2);

        // 4. Delete a file from confirmed tree -> rejected, broken attempt isolated, next retry completes Stage 1!
        unlink($treePath2.'/pnpm-lock.yaml');
        $rDeleted = $setup->run($in, null, true);
        self::assertFalse($rDeleted->ok);
        self::assertContains($rDeleted->errorCode, ['tree_expanded_size_mismatch', 'incomplete_release_tree', 'missing_tree_file']);
        self::assertDirectoryDoesNotExist(dirname($treePath2));
        self::assertFileExists($targetDir.'/private/verified/receipt.json');

        $rRecover2 = $setup->run($in, null, true);
        self::assertTrue($rRecover2->ok, $rRecover2->message);
        self::assertSame('handed_off', $rRecover2->stage);
        self::assertSame(0, $rRecover2->diagnostics['activationCalls']);
        self::assertSame(1, $store->countActivations());
    }

    /**
     * T05-R1-10: Real Setup offline behavior: fails before first activation when network unreachable;
     * continues offline with ZERO catalog/publisher calls once receipt + manifest + verified tree are saved!
     */
    public function testOfflineContinuationAfterVerifiedTreeAndOfflineFailureBeforeActivation(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 'offline');
        $key = 'KEY-OFFLINE-4466';
        $domain = 'offline.example.test';
        $store->seedLicense('lic-offline', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/offline-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);

        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));

        // 1. Offline BEFORE first binding -> fails cleanly at activation, current closed
        $dirFail = $this->tempRoot.'/offline-before';
        mkdir($dirFail, 0700, true);
        $inFail = $this->makeSetupInput($dirFail, 'http://127.0.0.1:1', $key, 'i-off-0', 'a-off-0', $domain, 'b1');
        $resFail = $setup->run($inFail, null, true);
        self::assertFalse($resFail->ok);
        self::assertSame('network', $resFail->stage);
        self::assertSame('network_response_lost', $resFail->errorCode);
        self::assertFalse(file_exists($dirFail.'/current'));

        // 2. Online Stage 0 up to verified tree (before Stage 1 Artisan), then sever catalog & issuer!
        $serverUrl = $this->startIssuerServer($keyring, 600);
        $dirOk = $this->tempRoot.'/offline-after';
        mkdir($dirOk, 0700, true);
        $opId = '019bf6ad-1656-7a8a-838b-5caf55918010';
        $inOnline = $this->makeSetupInput($dirOk, $serverUrl, $key, 'i-off-1', 'a-off-1', $domain, 'b1', false, $opId);
        $resOnline = $setup->run($inOnline, null, false);
        self::assertTrue($resOnline->ok, $resOnline->message);
        self::assertSame('configured', $resOnline->stage);

        // Point both issuerBaseUrl and catalogBaseUrl to unreachable dead port -> MUST complete Stage 1 offline!
        $inOffline = $this->makeSetupInput($dirOk, 'http://127.0.0.1:1', $key, 'i-off-1', 'a-off-1', $domain, 'b1', false, $opId);
        $resOffline = $setup->run($inOffline, null, true);
        self::assertTrue($resOffline->ok, 'Offline continuation with saved receipt+manifest+tree must succeed: '.$resOffline->message);
        self::assertSame('handed_off', $resOffline->stage);
        self::assertSame(0, $resOffline->diagnostics['activationCalls']);
        self::assertSame(0, $resOffline->diagnostics['lookupCalls']);
        self::assertSame(0, $resOffline->diagnostics['manifestFetches']);
        self::assertSame(0, $resOffline->diagnostics['deliveryGrants']);
    }

    /**
     * T05-R1-11: Persistent TrustRoots rotation across restarts, atomic manifest sequence floor before
     * download (rejecting older sequence after crash), studio base floor updates, ApplyReceipt on cached
     * receipt, and sequence_history_gap halt on incomplete history.
     */
    public function testPersistentTrustRotationSequenceFloorsStudioBaseFloorAndHistoryGapHalt(): void
    {
        $store = $this->freshIssuerStore();
        $kr1 = PublisherKeyring::generate(1, 'r1');
        $kr2 = PublisherKeyring::generate(2, 'r2');
        $key = 'KEY-TRUST-FLOOR-8899';
        $domain = 'floor.example.test';
        $store->seedLicense('lic-floor', $key, $this->product, $this->profile, $domain, ['b1', 'b2']);

        $dir = $this->tempRoot.'/floor-dir';
        mkdir($dir, 0700, true);
        $loc = new InstallLocation($dir);

        // 1. Apply and persist TrustRoots rotation v1 -> v2 via Setup::rotateTrust(), then verify restart uses v2!
        $rotSigned = $kr1->signRootRotation($kr2, '2026-12-01T00:00:00Z', '2027-12-31T23:59:59Z');
        $setupV1 = new Setup($kr1->trustRoots(['studio-test']), new Preflight(enforceNoAutoload: false));
        $rotated = $setupV1->rotateTrust(
            $loc,
            new RootProposal($rotSigned['payloadB64'], $rotSigned['signatures'], $rotSigned['trustSetRawBytes']),
            new DateTimeImmutable('2026-12-17T00:00:00Z'),
        );
        self::assertSame(2, $rotated->version);
        self::assertFileExists($loc->trustRootsPath());

        // Start publisher signing with kr2 (v2) and seed b2 (seq=2) + studio b2-studio-1 (seq=102, base=b2 seq=2)
        $relB2 = TestReleasePackager::buildSignedRelease($kr2, $this->tempRoot.'/floor-rel', 'b2', $this->product, $this->profile, 2);
        $relB1Old = TestReleasePackager::buildSignedRelease($kr2, $this->tempRoot.'/floor-rel', 'b1', $this->product, $this->profile, 1);
        $relB2Studio = TestReleasePackager::buildSignedRelease(
            keyring: $kr2,
            workDir: $this->tempRoot.'/floor-rel',
            releaseId: 'b2-studio-1',
            product: $this->product,
            profile: $this->profile,
            sequence: 102,
            isStudio: true,
            baseReleaseId: 'b2',
            baseManifestDigest: hash('sha256', $relB2['manifestEnvelope']),
            baseRelease: $relB2,
        );
        $store->seedRelease('b2', $this->product, $this->profile, null, $relB2['artifactDigest'], $relB2['archivePath'], $relB2['manifestEnvelope'], null, $relB2['fileInventory']);
        $store->seedRelease('b2-studio-1', $this->product, $this->profile, 'b2', $relB2Studio['artifactDigest'], $relB2Studio['archivePath'], $relB2Studio['manifestEnvelope'], $relB2['manifestEnvelope'], $relB2Studio['fileInventory']);
        $serverUrl = $this->startIssuerServer($kr2, 600);

        // Fresh Setup instance initialized with v1 embedded roots MUST automatically load persisted v2 roots!
        $setupRestart = new Setup($kr1->trustRoots(['studio-test']), new Preflight(enforceNoAutoload: false));
        $opId = '019bf6ad-1656-7a8a-838b-5caf55918011';
        $inStudio = $this->makeSetupInput($dir, $serverUrl, $key, 'i-fl-1', 'a-fl-1', $domain, 'b2-studio-1', true, $opId);

        // Crash right AFTER manifest verification BEFORE download -> BOTH studio (102) and base (2) floors MUST already be persisted!
        $resCrash = $setupRestart->run($inStudio, static function (string $point): void {
            if ($point === 'after_manifest_verified') {
                throw new BootstrapException('download', 'simulated_crash_after_manifest', 'Crash right after manifest acceptance.', 'retry');
            }
        }, false);
        self::assertFalse($resCrash->ok);
        self::assertSame('simulated_crash_after_manifest', $resCrash->errorCode);

        $persistedState = (new PrivateState())->load($loc);
        self::assertNotNull($persistedState);
        self::assertSame(2, $persistedState->trustVersion);
        self::assertSame(2, $persistedState->maxSequence['release:issuer-test:'.$this->profile] ?? null, 'Studio branch must persist base publisher floor too.');
        self::assertSame(102, $persistedState->maxSequence['studio:studio-test:'.$this->profile] ?? null);

        // 2. Replace catalog entry for 'b2-studio-1' with an OLDER sequence (seq=101 < 102) -> MUST reject with sequence_regression!
        $relB2StudioOld = TestReleasePackager::buildSignedRelease(
            keyring: $kr2,
            workDir: $this->tempRoot.'/floor-rel-old',
            releaseId: 'b2-studio-1',
            product: $this->product,
            profile: $this->profile,
            sequence: 101,
            isStudio: true,
            baseReleaseId: 'b2',
            baseManifestDigest: hash('sha256', $relB2['manifestEnvelope']),
            baseRelease: $relB2,
        );
        $store->seedRelease('b2-studio-1', $this->product, $this->profile, 'b2', $relB2StudioOld['artifactDigest'], $relB2StudioOld['archivePath'], $relB2StudioOld['manifestEnvelope'], $relB2['manifestEnvelope'], $relB2StudioOld['fileInventory']);

        $resRegr = $setupRestart->run($inStudio, null, false);
        self::assertFalse($resRegr->ok);
        self::assertSame('sequence_regression', $resRegr->errorCode);

        // 3. Cached receipt branch MUST call ApplyReceipt: tampering floor to sequence 5 on state while cached receipt has sequence 1 -> sequence_regression!
        $privateState = new PrivateState();
        $entStream = 'entitlement:issuer-test:i-fl-1';
        $tamperedMax = $persistedState->maxSequence;
        $tamperedDig = $persistedState->sequenceDigests;
        $tamperedMax[$entStream] = 5;
        $tamperedDig[$entStream] = str_repeat('e', 64);
        $privateState->persist($loc, $persistedState->with(maxSequence: $tamperedMax, sequenceDigests: $tamperedDig));

        $resCachedRegr = $setupRestart->run($inStudio, null, false);
        self::assertFalse($resCachedRegr->ok);
        self::assertSame('sequence_regression', $resCachedRegr->errorCode);

        // 4. History gap: maxSequence present WITHOUT matching sequenceDigests -> MUST halt with sequence_history_gap!
        $privateState->persist($loc, $persistedState->with(sequenceDigests: []));
        $resGap = $setupRestart->run($inStudio, null, false);
        self::assertFalse($resGap->ok);
        self::assertSame('sequence_history_gap', $resGap->errorCode);

        // 5. Trust history gap: removing trust-roots.json when state expects trustVersion=2 -> trust_history_gap!
        $privateState->persist($loc, $persistedState);
        unlink($loc->trustRootsPath());
        $resTrustGap = $setupRestart->run($inStudio, null, false);
        self::assertFalse($resTrustGap->ok);
        self::assertSame('trust_history_gap', $resTrustGap->errorCode);

        // 6. Trust version rollback: replacing trust-roots.json with v1 while state expects v2 -> trust_version_rollback!
        $privateState->persistTrustRoots($loc, $kr1->trustRoots(['studio-test']));
        $resTrustRollback = $setupRestart->run($inStudio, null, false);
        self::assertFalse($resTrustRollback->ok);
        self::assertSame('trust_version_rollback', $resTrustRollback->errorCode);
    }

    /**
     * T05-R1-12: Protected 0600 admin-bootstrap.json handoff in T06 config contract (no password in
     * installation.json or logs), plus strict StageOne structured result, operationId, postconditionDigest,
     * and commit token negative probes.
     */
    public function testStageOneStructuredResultAdminBootstrapHandoffAndNegativeProbes(): void
    {
        $store = $this->freshIssuerStore();
        $keyring = PublisherKeyring::generate(1, 's1');
        $key = 'KEY-STAGE1-CONTRACT-6611';
        $domain = 'stage1.example.test';
        $store->seedLicense('lic-s1', $key, $this->product, $this->profile, $domain, ['b1']);
        $rel = TestReleasePackager::buildSignedRelease($keyring, $this->tempRoot.'/s1-rel', 'b1', $this->product, $this->profile, 1);
        $store->seedRelease('b1', $this->product, $this->profile, null, $rel['artifactDigest'], $rel['archivePath'], $rel['manifestEnvelope'], null, $rel['fileInventory']);
        $serverUrl = $this->startIssuerServer($keyring, 600);

        $dir = $this->tempRoot.'/s1-dir';
        mkdir($dir, 0700, true);
        $setup = new Setup($keyring->trustRoots(), new Preflight(enforceNoAutoload: false));
        $opId = '019bf6ad-1656-7a8a-838b-5caf55918012';
        $adminPass = 'Stage1-Admin-Canary-9988!';

        $makeWithCmd = fn (?array $cmd): SetupInput => new SetupInput(
            installationId: 'i-s1-1',
            activationId: 'a-s1-1',
            operationId: $opId,
            profile: $this->profile,
            product: $this->product,
            domain: $domain,
            desiredRelease: 'b1',
            testMode: true,
            location: new InstallLocation($dir),
            appDb: new DatabaseConnectionSpec($this->pgAppHost, $this->pgAppPort, $this->pgAppDb, $this->pgAppUser, $this->pgAppPass, 'app-s1'),
            controlDb: new DatabaseConnectionSpec($this->pgCtrlHost, $this->pgCtrlPort, $this->pgCtrlDb, $this->pgCtrlUser, $this->pgCtrlPass, 'ctrl-s1'),
            activationKey: $key,
            adminEmail: 'admin@'.$domain,
            adminPassword: $adminPass,
            issuerBaseUrl: $serverUrl,
            catalogBaseUrl: $serverUrl,
            stage1Command: $cmd,
        );

        // Negative 1: Stage 1 exits 0 with empty stdout -> stage1_invalid_result
        $rEmpty = $setup->run($makeWithCmd([PHP_BINARY, '-r', 'exit(0);']), null, true);
        self::assertFalse($rEmpty->ok);
        self::assertSame('stage1_invalid_result', $rEmpty->errorCode);

        // Negative 2: Stage 1 returns wrong operationId -> stage1_operation_mismatch
        $rWrongOp = $setup->run($makeWithCmd([PHP_BINARY, '-r', 'echo json_encode(["ok"=>true,"operationId"=>"wrong-op","stage1CommitToken"=>"tok-12345678"]);']), null, true);
        self::assertFalse($rWrongOp->ok);
        self::assertSame('stage1_operation_mismatch', $rWrongOp->errorCode);

        // Negative 3: Stage 1 omits stage1CommitToken -> stage1_missing_commit_token
        $rNoTok = $setup->run($makeWithCmd([PHP_BINARY, '-r', 'echo json_encode(["ok"=>true,"operationId"=>"'.$opId.'"]);']), null, true);
        self::assertFalse($rNoTok->ok);
        self::assertSame('stage1_missing_commit_token', $rNoTok->errorCode);

        // Negative 4: Stage 1 returns mismatched postconditionDigest -> stage1_postcondition_mismatch
        $rBadPost = $setup->run($makeWithCmd([PHP_BINARY, '-r', 'echo json_encode(["ok"=>true,"operationId"=>"'.$opId.'","stage1CommitToken"=>"tok-12345678","postconditionDigest"=>"'.str_repeat('0', 64).'"]);']), null, true);
        self::assertFalse($rBadPost->ok);
        self::assertSame('stage1_postcondition_mismatch', $rBadPost->errorCode);

        // Positive: Real minimal artisan reads adminBootstrapPath (0600), checks postconditionDigest, returns valid commit token!
        $rOk = $setup->run($makeWithCmd(null), null, true);
        self::assertTrue($rOk->ok, $rOk->message);
        self::assertSame('handed_off', $rOk->stage);
        self::assertNotNull($rOk->stageResult?->stage1CommitToken);

        $configRaw = (string) file_get_contents($dir.'/shared/config/installation.json');
        self::assertStringNotContainsString($adminPass, $configRaw, 'Admin password must never appear in installation.json.');
        $configData = CanonicalJson::decodeStrict($configRaw);
        $adminFile = (string) ($configData['adminBootstrapPath'] ?? '');
        self::assertFileExists($adminFile);
        self::assertSame(0600, fileperms($adminFile) & 0777);
        $adminJson = CanonicalJson::decodeStrict((string) file_get_contents($adminFile));
        self::assertSame('admin-bootstrap.v1', $adminJson['format']);
        self::assertSame('admin@'.$domain, $adminJson['adminEmail']);
        self::assertSame($adminPass, $adminJson['adminPassword']);

        // Post-Stage-1 normal repeat reconciles stage1CommitToken with publisher via GET lookup (retry_confirmed)
        $rRepeat = $setup->run($makeWithCmd(null), null, false);
        self::assertTrue($rRepeat->ok, $rRepeat->message);
        self::assertSame(1, $rRepeat->diagnostics['lookupCalls'], 'Post-Stage-1 repeat must reconcile commit token with publisher.');
        self::assertSame(0, $rRepeat->diagnostics['activationCalls']);

        // Competing split-brain commit token on publisher detected -> 409 clone_split_brain
        $locS1 = new InstallLocation($dir);
        $ps = new PrivateState();
        $st = $ps->load($locS1);
        self::assertNotNull($st);
        $ps->persist($locS1, $st->with(stage1CommitToken: 'tok-splitbrain-9999'));
        $rSplit = $setup->run($makeWithCmd(null), null, false);
        self::assertFalse($rSplit->ok);
        self::assertSame('clone_split_brain', $rSplit->errorCode);
    }

    /**
     * T05-R1-15: Strict JSON `{}` vs `[]` distinction on validly signed documents AND strict
     * schema/stage/consistency validation in LocalState::fromArray() before resume.
     */
    public function testStrictJsonObjectVsArrayDistinctionAndLocalStateValidation(): void
    {
        $keyring = PublisherKeyring::generate(1, 'strict');
        $envVerifier = new EnvelopeVerifier($keyring->trustRoots());
        $recVerifier = new ReceiptVerifier();
        $entKey = $keyring->keyForRole('entitlement');
        $identity = new InstallationIdentity('i-strict', $this->product, $this->profile, 'strict.example.test', $entKey['issuer']);

        // 1. Validly signed entitlement.v1 with `"grantedReleases":{}` (JSON object instead of array!) -> invalid_granted_releases
        $rawObjForList = '{"addons":[],"domain":"strict.example.test","format":"entitlement.v1","grantedReleases":{},"installationId":"i-strict","issuedAt":"2026-12-17T00:00:00Z","issuer":"'.$entKey['issuer'].'","kid":"'.$entKey['kid'].'","licenseRef":"lic-s","mode":"active","product":"'.$this->product.'","profile":"'.$this->profile.'","receiptId":"r-1","runGrant":"perpetual","sequence":1,"updatesUntil":"2027-12-31T23:59:59Z"}';
        $signedObjForList = $keyring->signEnvelope('entitlement', [], $rawObjForList);
        $this->assertTrustExceptionCode(
            'invalid_granted_releases',
            static fn () => $recVerifier->verify($envVerifier->verify($signedObjForList, VerificationPurpose::Entitlement), $identity),
        );

        // 2. Validly signed entitlement.v1 with `"addons":{}` -> invalid_addons
        $rawAddonsObj = '{"addons":{},"domain":"strict.example.test","format":"entitlement.v1","grantedReleases":["b1"],"installationId":"i-strict","issuedAt":"2026-12-17T00:00:00Z","issuer":"'.$entKey['issuer'].'","kid":"'.$entKey['kid'].'","licenseRef":"lic-s","mode":"active","product":"'.$this->product.'","profile":"'.$this->profile.'","receiptId":"r-1","runGrant":"perpetual","sequence":1,"updatesUntil":"2027-12-31T23:59:59Z"}';
        $signedAddonsObj = $keyring->signEnvelope('entitlement', [], $rawAddonsObj);
        $this->assertTrustExceptionCode(
            'invalid_addons',
            static fn () => $recVerifier->verify($envVerifier->verify($signedAddonsObj, VerificationPurpose::Entitlement), $identity),
        );

        // 3. Trust set JSON with `"keys":{}` -> invalid_trust_set
        $badTrustSet = '{"algorithm":"Ed25519","keys":{},"testOnly":true}';
        $this->assertTrustExceptionCode(
            'invalid_trust_set',
            static fn () => TrustRoots::fromTrustSetJson($badTrustSet, 1, $keyring->rootKey()['kid'], $keyring->rootKey()['publicKeyB64']),
        );

        // 4. LocalState with missing required field -> invalid_local_state
        $this->assertTrustExceptionCode(
            'invalid_local_state',
            static fn () => LocalState::fromArray(['format' => LocalState::FORMAT, 'installationId' => 'i1']),
        );

        // 5. LocalState with unknown arbitrary stage -> invalid_local_state
        $validStateArr = (new LocalState('i1', 'a1', 'op1', 'b1', null, hash('sha256', 'i'), null, [], null, 'intent_saved', 1, null, null))->toArray();
        $badStage = $validStateArr;
        $badStage['stage'] = 'arbitrary_unknown_stage';
        $badStage['maxSequence'] = [];
        $this->assertTrustExceptionCode(
            'invalid_local_state',
            static fn () => LocalState::fromArray($badStage),
        );

        // 6. PrivateState::load() rejects JSON where `"maxSequence":[]` (array instead of object) before resume!
        $loc = new InstallLocation($this->tempRoot.'/strict-state');
        mkdir($loc->privateDir, 0700, true);
        $badStateJson = str_replace('"maxSequence":{}', '"maxSequence":[]', CanonicalJson::encode($validStateArr));
        self::assertStringContainsString('"maxSequence":[]', $badStateJson);
        file_put_contents($loc->statePath(), $badStateJson);
        $this->assertTrustExceptionCode(
            'invalid_local_state',
            static fn () => (new PrivateState())->load($loc),
        );
    }

    private function loadExampleTrustRoots(): TrustRoots
    {
        $rot = CanonicalJson::decodeStrict((string) file_get_contents($this->examplesDir.'/rotation.json'));
        $trustRaw = (string) file_get_contents($this->examplesDir.'/trust-test.json');

        return TrustRoots::fromTrustSetJson(
            rawTrustSetJson: $trustRaw,
            version: (int) $rot['initialTrust']['version'],
            rootKid: (string) $rot['initialTrust']['kid'],
            rootPublicKeyB64: (string) $rot['initialTrust']['publicKeyB64'],
            allowedStudioIssuers: ['studio-test'],
        );
    }

    private function freshIssuerStore(): PublisherStore
    {
        $store = PublisherStore::connectPgsql(
            $this->pgIssuerHost,
            $this->pgIssuerPort,
            $this->pgIssuerDb,
            $this->pgIssuerUser,
            $this->pgIssuerPass,
        );
        $store->resetSchema();

        return $store;
    }

    private function makeSetupInput(
        string $targetDir,
        string $serverUrl,
        string $activationKey,
        string $installationId,
        string $activationId,
        string $domain = 'site.example.test',
        string $desiredRelease = 'b1',
        bool $allowStudio = false,
        ?string $operationId = null,
    ): SetupInput {
        return new SetupInput(
            installationId: $installationId,
            activationId: $activationId,
            operationId: $operationId ?? ('019bf6ad-1656-7a8a-838b-'.bin2hex(random_bytes(6))),
            profile: $this->profile,
            product: $this->product,
            domain: $domain,
            desiredRelease: $desiredRelease,
            testMode: true,
            location: new InstallLocation($targetDir),
            appDb: new DatabaseConnectionSpec($this->pgAppHost, $this->pgAppPort, $this->pgAppDb, $this->pgAppUser, $this->pgAppPass, 'app-m1'),
            controlDb: new DatabaseConnectionSpec($this->pgCtrlHost, $this->pgCtrlPort, $this->pgCtrlDb, $this->pgCtrlUser, $this->pgCtrlPass, 'ctrl-m1'),
            activationKey: $activationKey,
            adminEmail: 'admin@'.$domain,
            adminPassword: 'Admin-Password-1234!',
            issuerBaseUrl: $serverUrl,
            catalogBaseUrl: $serverUrl,
            allowStudio: $allowStudio,
            allowedStudioIssuers: $allowStudio ? ['studio-test'] : [],
        );
    }

    private function startIssuerServer(PublisherKeyring $keyring, int $deliveryTtl = 600): string
    {
        $keyringPath = $this->tempRoot.'/keyring-'.bin2hex(random_bytes(4)).'.json';
        $keyring->saveToFile($keyringPath);

        // Pick an ephemeral free localhost TCP port
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($sock, "Unable to allocate free port: {$errstr}");
        $addr = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($addr, (int) strrpos($addr, ':') + 1);

        $env = array_merge($_ENV, getenv(), [
            'T05_ISSUER_KEYRING_FILE' => $keyringPath,
            'T05_ISSUER_PG_HOST' => $this->pgIssuerHost,
            'T05_ISSUER_PG_PORT' => (string) $this->pgIssuerPort,
            'T05_ISSUER_PG_DB' => $this->pgIssuerDb,
            'T05_ISSUER_PG_USER' => $this->pgIssuerUser,
            'T05_ISSUER_PG_PASS' => $this->pgIssuerPass,
            'T05_ISSUER_DELIVERY_TTL' => (string) $deliveryTtl,
            'TEST_ISSUER_FAULT_INJECTION' => '1',
        ]);

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->repoRoot.'/tests/Issuer/server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->repoRoot,
            $env,
        );
        self::assertIsResource($proc, 'Failed to launch test issuer HTTP server.');
        fclose($pipes[0]);
        $this->runningServers[] = $proc;

        $baseUrl = "http://127.0.0.1:{$port}";
        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $ch = curl_init($baseUrl.'/health');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            unset($ch);
            if ($code === 200 && is_string($body) && str_contains($body, 'flexcms-test-issuer')) {
                $ready = true;
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($ready, "Test issuer server on {$baseUrl} did not become healthy.");

        return $baseUrl;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function createCustomZip(string $path, array $files): string
    {
        @unlink($path);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    /**
     * @param  list<string>  $command
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runCommand(array $command, string $cwd, ?string $stdin = null): array
    {
        $proc = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
        );
        self::assertIsResource($proc);
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function assertTrustExceptionCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException({$expectedCode}), but succeeded.");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode, "Unexpected TrustException code: {$e->errorCode} ({$e->getMessage()})");
        }
    }

    private function assertBootstrapExceptionCode(string $expectedCode, callable $fn, ?int $expectedHttpStatus = null): void
    {
        try {
            $fn();
            self::fail("Expected BootstrapException({$expectedCode}), but succeeded.");
        } catch (BootstrapException $e) {
            self::assertSame($expectedCode, $e->errorCode, "Unexpected BootstrapException code: {$e->errorCode} ({$e->getMessage()})");
            if ($expectedHttpStatus !== null) {
                self::assertSame($expectedHttpStatus, $e->context['httpStatus'] ?? null);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (! file_exists($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && ! is_link($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function copyDir(string $src, string $dst): void
    {
        if (! is_dir($dst)) {
            mkdir($dst, 0700, true);
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst.'/'.$rel;
            if ($item->isDir()) {
                if (! is_dir($target)) {
                    mkdir($target, 0700, true);
                }
            } else {
                copy($item->getPathname(), $target);
                @chmod($target, fileperms($item->getPathname()) & 0777);
            }
        }
    }
}
