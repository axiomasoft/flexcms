<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use RuntimeException;
use Tests\Support\Publisher\PublisherKeyring;

final readonly class SetupSources
{
    /**
     * @param  list<string>  $trustFiles
     * @param  list<string>  $bootstrapFiles
     */
    public function __construct(
        public string $repoRoot,
        public array $trustFiles,
        public array $bootstrapFiles,
    ) {}

    public static function discover(string $repoRoot): self
    {
        $root = rtrim($repoRoot, '/');

        // Explicit topological order of pure Trust + Stage 0 Bootstrap sources (NO autoload.php, NO Laravel/vendor)
        $trustFiles = [
            $root.'/packages/delivery/src/Trust/TrustException.php',
            $root.'/packages/delivery/src/Trust/CanonicalJson.php',
            $root.'/packages/delivery/src/Trust/Data/VerificationPurpose.php',
            $root.'/packages/delivery/src/Trust/Data/TrustKey.php',
            $root.'/packages/delivery/src/Trust/Data/TrustRoots.php',
            $root.'/packages/delivery/src/Trust/Data/VerifiedPayload.php',
            $root.'/packages/delivery/src/Trust/Data/ReleaseExpectation.php',
            $root.'/packages/delivery/src/Trust/Data/VerifiedManifest.php',
            $root.'/packages/delivery/src/Trust/Data/InstallationIdentity.php',
            $root.'/packages/delivery/src/Trust/Data/VerifiedReceipt.php',
            $root.'/packages/delivery/src/Trust/Data/DeliveryRequest.php',
            $root.'/packages/delivery/src/Trust/Data/VerifiedDelivery.php',
            $root.'/packages/delivery/src/Trust/Data/RootProposal.php',
            $root.'/packages/delivery/src/Trust/Data/VerifiedTrustRoots.php',
            $root.'/packages/delivery/src/Trust/Data/SequenceFloor.php',
            $root.'/packages/delivery/src/Trust/Data/SequenceDecision.php',
            $root.'/packages/delivery/src/Trust/Data/ExternalCheckpoint.php',
            $root.'/packages/delivery/src/Trust/Data/ReceiptDecision.php',
            $root.'/packages/delivery/src/Trust/Data/RequestedAction.php',
            $root.'/packages/delivery/src/Trust/Data/PolicyDecision.php',
            $root.'/packages/delivery/src/Trust/EnvelopeVerifier.php',
            $root.'/packages/delivery/src/Trust/ReleaseVerifier.php',
            $root.'/packages/delivery/src/Trust/ReceiptVerifier.php',
            $root.'/packages/delivery/src/Trust/DeliveryVerifier.php',
            $root.'/packages/delivery/src/Trust/BlockDataVerifier.php',
            $root.'/packages/delivery/src/Trust/RotateTrust.php',
            $root.'/packages/delivery/src/Trust/SequenceGuard.php',
            $root.'/packages/delivery/src/Trust/ApplyReceipt.php',
            $root.'/packages/delivery/src/Trust/LocalPolicy.php',
        ];

        $bootstrapFiles = [
            $root.'/installer/src/BootstrapException.php',
            $root.'/installer/src/SecretScrubber.php',
            $root.'/installer/src/Data/InstallLocation.php',
            $root.'/installer/src/Data/DatabaseConnectionSpec.php',
            $root.'/installer/src/Data/InputStream.php',
            $root.'/installer/src/Data/SetupInput.php',
            $root.'/installer/src/Data/EnvironmentReport.php',
            $root.'/installer/src/Data/LockHandle.php',
            $root.'/installer/src/Data/LocalState.php',
            $root.'/installer/src/Data/ActivationRequest.php',
            $root.'/installer/src/Data/ActivationProof.php',
            $root.'/installer/src/Data/SignedEnvelope.php',
            $root.'/installer/src/Data/ActivationLookup.php',
            $root.'/installer/src/Data/TemporaryTarget.php',
            $root.'/installer/src/Data/DownloadResult.php',
            $root.'/installer/src/Data/VerifiedArchive.php',
            $root.'/installer/src/Data/VerifiedTree.php',
            $root.'/installer/src/Data/ConfigurationRef.php',
            $root.'/installer/src/Data/StageResult.php',
            $root.'/installer/src/Data/VerifiedFallback.php',
            $root.'/installer/src/Data/PointerResult.php',
            $root.'/installer/src/Data/SetupResult.php',
            $root.'/installer/src/Input.php',
            $root.'/installer/src/Preflight.php',
            $root.'/installer/src/ReleaseLock.php',
            $root.'/installer/src/PrivateState.php',
            $root.'/installer/src/HttpTransport.php',
            $root.'/installer/src/ActivationClient.php',
            $root.'/installer/src/CatalogClient.php',
            $root.'/installer/src/ArtifactVerifier.php',
            $root.'/installer/src/StagingTree.php',
            $root.'/installer/src/SharedConfiguration.php',
            $root.'/installer/src/StageOne.php',
            $root.'/installer/src/EmergencySwitch.php',
            $root.'/installer/src/SetupActivationFlow.php',
            $root.'/installer/src/SetupStepRunner.php',
            $root.'/installer/src/Setup.php',
        ];

        return new self($root, $trustFiles, $bootstrapFiles);
    }
}

final readonly class SetupArtifact
{
    /**
     * @param  array<string, string>  $sourceDigests
     */
    public function __construct(
        public string $path,
        public string $sha256,
        public int $bytes,
        public int $trustVersion,
        public string $trustSetDigest,
        public array $sourceDigests,
    ) {}
}

final readonly class BuildSetup
{
    private const array FORBIDDEN_IMPORTS = [
        'Illuminate\\',
        'Laravel\\',
        'Filament\\',
        'Livewire\\',
        'Commerz\\',
        'CoreX\\',
        'Packman\\',
        'AzGuard\\',
        'Vaulter\\',
        'vendor/autoload.php',
    ];

    private function assertNoForbiddenDependencies(string $raw, string $relative): void
    {
        $tokens = token_get_all($raw);
        foreach ($tokens as $token) {
            if (! is_array($token)) {
                continue;
            }
            [$id, $text] = $token;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                throw new RuntimeException("Forbidden runtime file inclusion '{$text}' found in standalone source '{$relative}'.");
            }
            foreach (self::FORBIDDEN_IMPORTS as $forbidden) {
                if ($forbidden === 'vendor/autoload.php' && $id === T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                if (str_contains($text, $forbidden)) {
                    throw new RuntimeException("Forbidden dependency '{$forbidden}' found in standalone source '{$relative}'.");
                }
            }
        }
    }

    public function build(SetupSources $sources, TrustRoots $trustRoots, string $outputPath): SetupArtifact
    {
        $allFiles = array_merge($sources->trustFiles, $sources->bootstrapFiles);
        $sourceDigests = [];
        $blocks = [];

        foreach ($allFiles as $file) {
            if (! is_file($file)) {
                throw new RuntimeException("Missing setup source file: {$file}");
            }
            $relative = ltrim(substr($file, strlen($sources->repoRoot)), '/');
            $raw = (string) file_get_contents($file);

            $this->assertNoForbiddenDependencies($raw, $relative);

            $sourceDigests[$relative] = hash('sha256', $raw);
            $blocks[] = $this->wrapInBracketedNamespace($raw, $relative);
        }

        ksort($sourceDigests, SORT_STRING);
        $trustRootsJson = CanonicalJson::encode($trustRoots->toArray());
        $sourceManifestJson = CanonicalJson::encode($sourceDigests);

        $header = <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

// FlexCMS Standalone Stage 0 Bootstrap Installer (flex-setup.php)
// Generated deterministically by tools/release/BuildSetup.php from verified Trust & Bootstrap sources.
// Zero external dependencies; does not load vendor/autoload.php or Laravel before Stage 1 handoff.

PHP;

        $entrypoint = $this->buildCliEntrypoint($trustRootsJson, $sourceManifestJson);
        $fullContent = $header."\n".implode("\n\n", $blocks)."\n\n".$entrypoint."\n";

        $outDir = dirname($outputPath);
        if (! is_dir($outDir) && ! @mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
            throw new RuntimeException("Unable to create output directory: {$outDir}");
        }

        $tmp = $outputPath.'.tmp.'.(getmypid() ?: 0).'.'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $fullContent) !== strlen($fullContent)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write standalone artifact: {$outputPath}");
        }
        @chmod($tmp, 0755);
        if (! @rename($tmp, $outputPath)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to atomically move standalone artifact to: {$outputPath}");
        }

        return new SetupArtifact(
            path: $outputPath,
            sha256: hash('sha256', $fullContent),
            bytes: strlen($fullContent),
            trustVersion: $trustRoots->version,
            trustSetDigest: $trustRoots->trustSetDigest,
            sourceDigests: $sourceDigests,
        );
    }

    private function wrapInBracketedNamespace(string $raw, string $relative): string
    {
        $code = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $code = preg_replace('/^<\?php\s*/', '', $code, 1) ?? $code;
        $code = preg_replace('/declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/', '', $code, 1) ?? $code;

        if (preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $code, $m) !== 1) {
            throw new RuntimeException("Unable to extract namespace from {$relative}");
        }
        $namespace = $m[1];
        $body = preg_replace('/^namespace\s+[A-Za-z0-9_\\\\]+\s*;\s*/m', '', $code, 1) ?? $code;
        $body = trim($body);

        return "// source: {$relative}\nnamespace {$namespace} {\n{$body}\n}";
    }

    private function buildCliEntrypoint(string $trustRootsJson, string $sourceManifestJson): string
    {
        $exportedTrust = var_export($trustRootsJson, true);
        $exportedSources = var_export($sourceManifestJson, true);

        return <<<PHP
namespace {
    use FlexCMS\Delivery\Bootstrap\BootstrapException;
    use FlexCMS\Delivery\Bootstrap\Data\InputStream;
    use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
    use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
    use FlexCMS\Delivery\Bootstrap\EmergencySwitch;
    use FlexCMS\Delivery\Bootstrap\Input;
    use FlexCMS\Delivery\Bootstrap\Preflight;
    use FlexCMS\Delivery\Bootstrap\ReleaseLock;
    use FlexCMS\Delivery\Bootstrap\Setup;
    use FlexCMS\Delivery\Trust\CanonicalJson;
    use FlexCMS\Delivery\Trust\Data\RootProposal;
    use FlexCMS\Delivery\Trust\Data\TrustRoots;
    use FlexCMS\Delivery\Trust\TrustException;

    const FLEXCMS_SETUP_TRUST_ROOTS_JSON = {$exportedTrust};
    const FLEXCMS_SETUP_SOURCE_MANIFEST_JSON = {$exportedSources};

    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        echo "CLI only\\n";
        exit(1);
    }

    \$argvList = \$_SERVER['argv'] ?? [];
    \$command = \$argvList[1] ?? 'self-check';
    \$args = array_values(array_slice(\$argvList, 2));

    \$trustRoots = TrustRoots::fromArray(CanonicalJson::decodeStrict(FLEXCMS_SETUP_TRUST_ROOTS_JSON));
    \$includedAtStart = get_included_files();

    \$hasAutoload = static function (array \$files): bool {
        foreach (\$files as \$f) {
            if (str_contains(str_replace('\\\\', '/', \$f), '/vendor/autoload.php')) {
                return true;
            }
        }
        return false;
    };

    try {
        if (\$command === 'self-check') {
            echo CanonicalJson::encode([
                'ok' => ! \$hasAutoload(\$includedAtStart),
                'phpVersion' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'autoloadLoaded' => \$hasAutoload(\$includedAtStart),
                'includedFiles' => \$includedAtStart,
                'trustVersion' => \$trustRoots->version,
                'trustSetDigest' => \$trustRoots->trustSetDigest,
                'sourceCount' => count(CanonicalJson::decodeStrict(FLEXCMS_SETUP_SOURCE_MANIFEST_JSON)),
            ])."\\n";
            exit(\$hasAutoload(\$includedAtStart) ? 1 : 0);
        }

        if (\$command === 'verify-env') {
            \$inputReader = new Input();
            \$setupInput = \$inputReader->read(\$args, InputStream::fromRealStdin());
            \$preflight = new Preflight(enforceNoAutoload: true);
            \$report = \$preflight->inspect(\$setupInput);
            echo CanonicalJson::encode([
                'ok' => \$report->passed,
                'stage' => 'preflight',
                'errorCode' => \$report->firstErrorCode,
                'phpVersion' => \$report->phpVersion,
                'sapi' => \$report->sapi,
                'autoloadLoaded' => \$report->autoloadLoaded,
                'includedFiles' => \$report->includedFiles,
                'appDbConnected' => \$report->appDbConnected,
                'controlDbConnected' => \$report->controlDbConnected,
                'databasesSeparate' => \$report->databasesSeparate,
                'errors' => \$report->errors,
            ])."\\n";
            exit(\$report->passed ? 0 : 1);
        }

        if (\$command === 'install') {
            \$runStageOne = ! in_array('--stage0-only', \$args, true);
            \$inputReader = new Input();
            \$setupInput = \$inputReader->read(\$args, InputStream::fromRealStdin());
            \$setup = new Setup(trustRoots: \$trustRoots);
            \$result = \$setup->run(\$setupInput, null, \$runStageOne);
            \$out = \$result->toArray();
            \$out['includedFilesBeforeHandoff'] = \$result->includedFilesBeforeHandoff;
            echo CanonicalJson::encode(\$out)."\\n";
            exit(\$result->ok ? 0 : 1);
        }

        if (\$command === 'rotate-trust') {
            \$raw = (string) stream_get_contents(STDIN);
            \$data = CanonicalJson::decodeStrict(\$raw);
            if (! is_array(\$data) || ! isset(\$data['targetDir'], \$data['payloadB64'], \$data['signatures'], \$data['trustSetRawBytes'])) {
                throw new BootstrapException('rotate_trust', 'invalid_input', 'Rotation JSON object required on stdin.');
            }
            \$location = new InstallLocation((string) \$data['targetDir']);
            \$proposal = new RootProposal(
                payloadB64: (string) \$data['payloadB64'],
                signatures: (array) \$data['signatures'],
                trustSetRawBytes: (string) \$data['trustSetRawBytes'],
            );
            \$now = isset(\$data['now']) && is_string(\$data['now']) && \$data['now'] !== ''
                ? CanonicalJson::parseRfc3339Utc(\$data['now'], 'now')
                : null;
            \$verified = (new Setup(trustRoots: \$trustRoots))->rotateTrust(\$location, \$proposal, \$now);
            echo CanonicalJson::encode([
                'ok' => true,
                'stage' => 'rotate_trust',
                'version' => \$verified->version,
                'previous' => \$verified->previous,
                'kid' => \$verified->kid,
                'trustSetDigest' => \$verified->trustSetDigest,
            ])."\\n";
            exit(0);
        }

        if (\$command === 'emergency-switch') {
            \$raw = (string) stream_get_contents(STDIN);
            \$data = CanonicalJson::decodeStrict(\$raw);
            if (! is_array(\$data)) {
                throw new BootstrapException('emergency_switch', 'invalid_input', 'Fallback JSON object required on stdin.');
            }
            \$location = new InstallLocation((string) (\$data['targetDir'] ?? ''));
            \$lockService = new ReleaseLock();
            \$lock = \$lockService->acquire(\$location, (string) (\$data['operationId'] ?? 'emergency-switch'));
            try {
                \$switcher = new EmergencySwitch(\$lockService, \$trustRoots);
                \$fallback = \$switcher->prepareFallback(
                    currentLink: (string) (\$data['currentLink'] ?? \$location->currentLink),
                    previousReleaseDir: (string) (\$data['previousReleaseDir'] ?? ''),
                    previousManifestPath: (string) (\$data['previousManifestPath'] ?? ''),
                    compatibilityProofPath: (string) (\$data['compatibilityProofPath'] ?? ''),
                    expectedCurrentTarget: (string) (\$data['expectedCurrentTarget'] ?? ''),
                    baseManifestPath: isset(\$data['baseManifestPath']) && is_string(\$data['baseManifestPath']) ? \$data['baseManifestPath'] : null,
                );
                \$ptr = \$switcher->restore(\$fallback, \$lock);
                echo CanonicalJson::encode([
                    'ok' => \$ptr->switched,
                    'stage' => 'emergency_switch',
                    'releaseId' => \$ptr->releaseId,
                    'previousTarget' => \$ptr->previousTarget,
                    'newTarget' => \$ptr->newTarget,
                ])."\\n";
                exit(0);
            } finally {
                \$lockService->release(\$lock);
            }
        }

        fwrite(STDERR, CanonicalJson::encode([
            'ok' => false,
            'stage' => 'cli',
            'errorCode' => 'unknown_command',
            'message' => "Unknown command '{\$command}'. Expected: install, verify-env, rotate-trust, emergency-switch, self-check.",
        ])."\\n");
        exit(2);
    } catch (BootstrapException|TrustException \$e) {
        \$stage = \$e instanceof BootstrapException ? \$e->stage : \$e->stage;
        echo CanonicalJson::encode([
            'ok' => false,
            'stage' => \$stage,
            'errorCode' => \$e->errorCode,
            'message' => \$e->getMessage(),
            'autoloadLoaded' => \$hasAutoload(get_included_files()),
        ])."\\n";
        exit(1);
    }
}
PHP;
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $repoRoot = dirname(__DIR__, 2);
    if (is_file($repoRoot.'/vendor/autoload.php')) {
        require_once $repoRoot.'/vendor/autoload.php';
    } else {
        foreach (SetupSources::discover($repoRoot)->trustFiles as $trustFile) {
            require_once $trustFile;
        }
    }
    $outputPath = '';
    $useFixtureTrust = false;
    $trustRootsFile = '';
    foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
        if (str_starts_with($arg, '--output=')) {
            $outputPath = substr($arg, 9);
        } elseif ($arg === '--fixture-trust') {
            $useFixtureTrust = true;
        } elseif (str_starts_with($arg, '--signing-key-file=')) {
            $trustRootsFile = substr($arg, 19);
        }
    }

    if ($outputPath === '') {
        fwrite(STDERR, "Usage: php tools/release/BuildSetup.php --output=<path/to/flex-setup.php> [--fixture-trust | --signing-key-file=<path>]\n");
        exit(2);
    }

    if ($useFixtureTrust) {
        require_once $repoRoot.'/tests/Support/Publisher/PublisherKeyring.php';
        $trustRoots = PublisherKeyring::deterministicTestFixture(1)->trustRoots();
    } elseif ($trustRootsFile !== '') {
        $data = CanonicalJson::decodeStrict((string) file_get_contents($trustRootsFile));
        $trustRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: CanonicalJson::encode($data['trustSet'] ?? $data),
            version: (int) ($data['version'] ?? 1),
            rootKid: (string) ($data['rootKid'] ?? ''),
            rootPublicKeyB64: (string) ($data['rootPublicKeyB64'] ?? ''),
            allowedStudioIssuers: array_values($data['allowedStudioIssuers'] ?? []),
        );
    } else {
        $rot = CanonicalJson::decodeStrict((string) file_get_contents($repoRoot.'/plan/examples/installer/rotation.json'));
        $trustRaw = (string) file_get_contents($repoRoot.'/plan/examples/installer/trust-test.json');
        $trustRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: $trustRaw,
            version: (int) $rot['initialTrust']['version'],
            rootKid: (string) $rot['initialTrust']['kid'],
            rootPublicKeyB64: (string) $rot['initialTrust']['publicKeyB64'],
            allowedStudioIssuers: ['studio-test'],
        );
    }

    $builder = new BuildSetup;
    $sources = SetupSources::discover($repoRoot);
    $artifact = $builder->build($sources, $trustRoots, $outputPath);

    echo CanonicalJson::encode([
        'ok' => true,
        'path' => $artifact->path,
        'sha256' => $artifact->sha256,
        'bytes' => $artifact->bytes,
        'trustVersion' => $artifact->trustVersion,
        'trustSetDigest' => $artifact->trustSetDigest,
        'sourceCount' => count($artifact->sourceDigests),
    ])."\n";
    exit(0);
}
