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

require_once dirname(__DIR__, 3).'/installer/src/autoload.php';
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
require_once $argv[1];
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
            $cmd = [PHP_BINARY, '-r', $script, $this->repoRoot.'/installer/src/autoload.php', $loc->rootDir];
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
        $keyring = PublisherKeyring::generate(1, 'e2e');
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
        $emptyDir = $this->tempRoot.'/empty-host';
        mkdir($emptyDir, 0700, true);
        $builder = new BuildSetup();
        $sources = SetupSources::discover($this->repoRoot);
        $art1 = $builder->build($sources, $keyring->trustRoots(), $emptyDir.'/flex-setup.php');
        $art2 = $builder->build($sources, $keyring->trustRoots(), $this->tempRoot.'/flex-setup-check.php');
        self::assertSame($art1->sha256, $art2->sha256, 'BuildSetup output must be bit-for-bit deterministic.');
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
        $artVerifier = new ArtifactVerifier();
        $staging = new StagingTree();
        $privateState = new PrivateState();

        $loc = new InstallLocation($this->tempRoot.'/stage-neg');
        mkdir($loc->rootDir, 0700, true);
        $savedReceipt = '{"format":"entitlement.v1","marker":"preserved"}';
        $privateState->persistVerifiedArtifact($loc, 'receipt.json', $savedReceipt);
        $baseState = new LocalState('i-st', 'a-st', 'op-st', 'b1', null, hash('sha256', 'intent'), hash('sha256', $savedReceipt), [], null, 'activated', 1, null, null, true);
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

        // Helper to run negative zip through StagingTree and assert incomplete attempt dir removed while receipt/state preserved!
        $assertStagingRejects = function (string $attemptId, string $zipPath, int $expandedSize, string $expectedCode, ?array $inventory = null) use ($keyring, $envVerifier, $relVerifier, $artVerifier, $staging, $loc, $platform, $now, $privateState, $savedReceipt): void {
            $zipDigest = (string) hash_file('sha256', $zipPath);
            $zipSize = (int) filesize($zipPath);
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
            $man = $relVerifier->verify(
                $envVerifier->verify($manEnv, VerificationPurpose::Release),
                new ReleaseExpectation($this->product, $this->profile, $platform, $now),
            );
            $verArch = $artVerifier->verify($man, new DownloadResult($zipPath, $zipSize, $zipDigest, 'ref'));

            $this->assertBootstrapExceptionCode(
                $expectedCode,
                static fn () => $staging->prepare($verArch, $man, $loc, $attemptId, $inventory, true),
            );

            // B · Возврат: incomplete staging attempt removed, receipt & private state preserved!
            self::assertDirectoryDoesNotExist($loc->stagingDir.'/'.$attemptId);
            self::assertSame($savedReceipt, $privateState->loadVerifiedArtifact($loc, 'receipt.json'));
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
        $assertStagingRejects('extra-php', $relExtra['archivePath'], $relExtra['expandedSize'], 'extra_php_file', $rel['fileInventory']);

        $tamperedInventory = $rel['fileInventory'];
        $tamperedInventory['artisan'] = str_repeat('0', 64);
        $assertStagingRejects('bad-hash', $rel['archivePath'], $rel['expandedSize'], 'tree_file_digest_mismatch', $tamperedInventory);

        // 9. Valid staging succeeds, and attempting to REUSE the same attemptId fails with staging_attempt_reuse_forbidden
        $verGood = $artVerifier->verify($manifest, new DownloadResult($rel['archivePath'], $rel['size'], $rel['artifactDigest'], 'ref'));
        $tree = $staging->prepare($verGood, $manifest, $loc, 'good-1', $rel['fileInventory'], true);
        self::assertDirectoryExists($tree->treeDir);
        $this->assertBootstrapExceptionCode(
            'staging_attempt_reuse_forbidden',
            static fn () => $staging->prepare($verGood, $manifest, $loc, 'good-1', $rel['fileInventory'], true),
        );

        // 10. SharedConfiguration crash recovery (reuse existing app.key) & halt on lost used app.key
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

        // Once fingerprint IS recorded in state, losing app.key MUST HALT (never silently rotate!)
        $stateWithKey = $baseState->with(appKeyFingerprint: $cfg1->appKeyFingerprint, configDigest: $cfg1->configDigest);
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

        // Also test temporary directory unavailability after activation: fixing permissions does NOT re-consume key!
        $freshServerUrl = $this->startIssuerServer($keyring, 600);
        $stagingDir = $targetDir.'/private/staging';
        mkdir($stagingDir, 0500, true);
        $inBlocked = $this->makeSetupInput($targetDir, $freshServerUrl, $key, 'i-exp-1', 'a-exp-1', $domain, 'b1', false, $opId);
        $resBlocked = $setup->run($inBlocked, null, false);
        // Note: if running as root inside Docker, chmod 0500 is still writable; handle both root and non-root deterministically
        chmod($stagingDir, 0700);
        if (! $resBlocked->ok) {
            self::assertSame(1, $store->countActivations(), 'Directory unavailability must NOT re-consume activation key.');
            $in2 = $this->makeSetupInput($targetDir, $freshServerUrl, $key, 'i-exp-1', 'a-exp-1', $domain, 'b1', false, $opId);
            $res2 = $setup->run($in2, null, true);
            self::assertTrue($res2->ok, $res2->message);
            self::assertSame(0, $res2->diagnostics['activationCalls']);
            self::assertSame(0, $res2->diagnostics['lookupCalls']);
            self::assertSame(1, $store->countActivations(), 'Renewing expired delivery must NOT consume a second activation.');
            self::assertSame(2, $store->countDeliveries());
        } else {
            self::assertSame(0, $resBlocked->diagnostics['activationCalls']);
            self::assertSame(0, $resBlocked->diagnostics['lookupCalls']);
            self::assertSame(1, $store->countActivations(), 'Renewing expired delivery must NOT consume a second activation.');
            self::assertSame(2, $store->countDeliveries());
        }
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

    public function testEmergencySwitchAtomicRollbackAndIncompleteProofRefusal(): void
    {
        $root = $this->tempRoot.'/emg';
        $b1 = $root.'/releases/b1';
        $b2 = $root.'/releases/b2';
        mkdir($b1, 0700, true);
        mkdir($b2, 0700, true);
        $current = $root.'/current';
        symlink($b1, $current);
        $beforeTarget = readlink($current);

        // Simulate upgrade to broken b2 (dirty != before)
        unlink($current);
        symlink($b2, $current);
        self::assertNotSame($beforeTarget, readlink($current));

        $loc = new InstallLocation($root);
        $lockService = new ReleaseLock();
        $lock = $lockService->acquire($loc, 'op-emg');
        $switcher = new EmergencySwitch($lockService);

        try {
            // Negative 1: incomplete fallback proof (writeBarrierVerified = false) -> pointer unchanged
            $this->assertBootstrapExceptionCode(
                'incomplete_fallback_proof',
                static fn () => $switcher->restore(new VerifiedFallback(
                    currentLink: $current,
                    previousReleaseDir: $b1,
                    previousReleaseId: 'b1',
                    previousManifestDigest: hash('sha256', 'b1'),
                    expectedCurrentTarget: $b2,
                    schemaCompatibilityDigest: hash('sha256', 'compat'),
                    writeBarrierVerified: false,
                ), $lock),
            );
            self::assertSame($b2, readlink($current));

            // Negative 2: unexpected current pointer -> pointer unchanged
            $this->assertBootstrapExceptionCode(
                'unexpected_current_target',
                static fn () => $switcher->restore(new VerifiedFallback(
                    currentLink: $current,
                    previousReleaseDir: $b1,
                    previousReleaseId: 'b1',
                    previousManifestDigest: hash('sha256', 'b1'),
                    expectedCurrentTarget: $b1,
                    schemaCompatibilityDigest: hash('sha256', 'compat'),
                    writeBarrierVerified: true,
                ), $lock),
            );
            self::assertSame($b2, readlink($current));

            // Positive: valid complete fallback proof -> atomically switches back to b1 (after == before)
            $res = $switcher->restore(new VerifiedFallback(
                currentLink: $current,
                previousReleaseDir: $b1,
                previousReleaseId: 'b1',
                previousManifestDigest: hash('sha256', 'b1'),
                expectedCurrentTarget: $b2,
                schemaCompatibilityDigest: hash('sha256', 'compat'),
                writeBarrierVerified: true,
            ), $lock);
            self::assertTrue($res->switched);
            self::assertSame('b1', $res->releaseId);
            self::assertSame(realpath($beforeTarget), realpath((string) readlink($current)));
        } finally {
            $lockService->release($lock);
        }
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
}
