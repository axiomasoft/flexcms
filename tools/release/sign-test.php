<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use Tests\Support\Publisher\PublisherKeyring;
use ZipArchive;

require_once 'vendor/autoload.php';
if (is_file('bootstrap/local-autoload.php')) {
    require_once 'bootstrap/local-autoload.php';
}
require_once __DIR__.'/../../tests/Support/Publisher/PublisherKeyring.php';
require __DIR__.'/verify.php';

[, $out, $commit] = $argv;
check(getenv('APP_ENV') === 'testing' && $plan->release !== [] && CanonicalJson::isLowerHex($commit, 40), 'test build only');
$keys = PublisherKeyring::deterministicTestFixture();
$roots = $keys->trustRoots();
check($roots->testOnly && file_get_contents('bootstrap/trust.json') === CanonicalJson::encode($roots->toArray()), 'test roots');
check(file_get_contents('bootstrap/registry.json') === CanonicalJson::encode($plan->modules), 'registry');
foreach (['bootstrap/schema-plan.json' => 'migrations', 'public/build/manifest.json' => null] as $path => $key) {
    $document = readJson($path);
    $pins = $key === null ? $document : $document[$key];
    check($pins !== [], "empty $path");
    foreach ($pins as $file => $hash) {
        check(hash_file('sha256', $file) === $hash, "release drift $file");
    }
}
$archive = "$out/application.zip";
$artifact = readJson("$out/artifact.json");
foreach ($artifact['artifacts'] as $file => $digest) {
    check(basename($file) === $file && hash_file('sha256', "$out/$file") === $digest, "artifact drift $file");
}
$tree = readJson("$out/tree.json");
$zip = new ZipArchive;
check($zip->open($archive, ZipArchive::CHECKCONS) === true && $zip->numFiles === count($tree), 'archive inventory');
$expanded = 0;
foreach ($tree as $path => $file) {
    $bytes = $zip->getFromName($path);
    check(is_string($bytes) && strlen($bytes) === $file['bytes'] && hash('sha256', $bytes) === $file['sha256']
        && realpath($path) === getcwd().'/'.$path && hash_file('sha256', $path) === $file['sha256'], "archive drift $path");
    $expanded += strlen($bytes);
}
$zip->close();
$digests = [];
foreach ([
    'packageSetDigest' => 'bootstrap/plan.json', 'composerLockDigest' => 'composer.lock',
    'pnpmLockDigest' => 'pnpm-lock.yaml', 'assetsDigest' => 'public/build/manifest.json',
    'registryDigest' => 'bootstrap/registry.json', 'schemaPlanDigest' => 'bootstrap/schema-plan.json',
] as $field => $path) {
    $digests[$field] = $tree[$path]['sha256'];
}
check($digests['packageSetDigest'] === hash_file('sha256', "$out/plan.json"), 'exported plan');
$platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')];
$product = $plan->profile === 'store' ? 'flexstore' : 'flexcms';
$key = $keys->keyForRole('release');
$digest = hash_file('sha256', $archive);
$envelope = $keys->signEnvelope('release', [
    'format' => 'release.v1', 'issuer' => $key['issuer'], 'kid' => $key['kid'],
    'product' => $product, 'profile' => $plan->profile, 'releaseId' => $plan->release['id'],
    'sequence' => match ($plan->release['id']) {
        'b0' => 1, 'b1' => 2
    },
    'sourceCommit' => $commit, ...$digests, 'platform' => $platform,
    'readRange' => [1, 2], 'writeRange' => [1, 2], 'artifactDigest' => $digest,
    'size' => filesize($archive), 'expandedSize' => $expanded, 'expiresAt' => '2027-12-31T23:59:59Z',
]);
$verifier = new EnvelopeVerifier($roots);
(new ReleaseVerifier($verifier))->verify($verifier->verify($envelope, VerificationPurpose::Release),
    new ReleaseExpectation($product, $plan->profile, $platform, new \DateTimeImmutable, desiredRelease: $plan->release['id']));
check(file_put_contents("$out/manifest.json", $envelope) === strlen($envelope), 'manifest');
$checksum = "$digest  application.zip\n";
check(file_put_contents("$out/application.zip.sha256", $checksum) === strlen($checksum), 'digest');
