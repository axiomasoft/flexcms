<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use Tests\Support\Publisher\PublisherKeyring;
use ZipArchive;

$cwd = getcwd();
if ($cwd === false) {
    throw new \RuntimeException('missing cwd');
}
require_once $cwd.'/vendor/autoload.php';
if (is_file($cwd.'/bootstrap/local-autoload.php')) {
    require_once $cwd.'/bootstrap/local-autoload.php';
}
require_once __DIR__.'/../../tests/Support/Publisher/PublisherKeyring.php';
$plan = ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json');
require __DIR__.'/verify.php';

$cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$out = asString($cliArgs[1] ?? null, 'missing output dir arg');
$commit = asString($cliArgs[2] ?? null, 'missing commit arg');
check(getenv('APP_ENV') === 'testing' && $plan->release !== [] && CanonicalJson::isLowerHex($commit, 40), 'test build only');
$keys = PublisherKeyring::deterministicTestFixture();
$roots = $keys->trustRoots();
check($roots->testOnly && file_get_contents('bootstrap/trust.json') === CanonicalJson::encode($roots->toArray()), 'test roots');
check(file_get_contents('bootstrap/registry.json') === CanonicalJson::encode($plan->modules), 'registry');
foreach (['bootstrap/schema-plan.json' => 'migrations', 'public/build/manifest.json' => null] as $path => $key) {
    $document = readJson($path);
    $pins = $key === null ? $document : asArray($document[$key] ?? null, "missing $key in $path");
    check($pins !== [], "empty $path");
    foreach ($pins as $file => $hash) {
        check(is_string($file) && is_string($hash) && hash_file('sha256', $file) === $hash, "release drift $file");
    }
}
$archive = "$out/application.zip";
$artifact = readJson("$out/artifact.json");
foreach (asArray($artifact['artifacts'] ?? null, 'missing artifacts') as $file => $digest) {
    check(is_string($file) && is_string($digest) && basename($file) === $file && hash_file('sha256', "$out/$file") === $digest, "artifact drift $file");
}
$tree = readJson("$out/tree.json");
$zip = new ZipArchive;
check($zip->open($archive, ZipArchive::CHECKCONS) === true && $zip->numFiles === count($tree), 'archive inventory');
$expanded = 0;
foreach ($tree as $path => $file) {
    $pathStr = asString($path, 'invalid tree path');
    $fileArr = asArray($file, "invalid tree entry $pathStr");
    $bytes = $zip->getFromName($pathStr);
    $expectedSha = asString($fileArr['sha256'] ?? null, "invalid sha $pathStr");
    if (! is_string($bytes)) {
        throw new \RuntimeException("missing archive entry $pathStr");
    }
    check(strlen($bytes) === ($fileArr['bytes'] ?? null) && hash('sha256', $bytes) === $expectedSha
        && realpath($pathStr) === $cwd.'/'.$pathStr && hash_file('sha256', $pathStr) === $expectedSha, "archive drift $pathStr");
    $expanded += strlen($bytes);
}
$zip->close();
$digests = [];
foreach ([
    'packageSetDigest' => 'bootstrap/plan.json', 'composerLockDigest' => 'composer.lock',
    'pnpmLockDigest' => 'pnpm-lock.yaml', 'assetsDigest' => 'public/build/manifest.json',
    'registryDigest' => 'bootstrap/registry.json', 'schemaPlanDigest' => 'bootstrap/schema-plan.json',
] as $field => $path) {
    $entry = asArray($tree[$path] ?? null, "missing tree entry $path");
    $digests[$field] = asString($entry['sha256'] ?? null, "missing sha $path");
}
check($digests['packageSetDigest'] === hash_file('sha256', "$out/plan.json"), 'exported plan');
$platform = ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')];
$product = $plan->profile === 'store' ? 'flexstore' : 'flexcms';
$key = $keys->keyForRole('release');
$digest = asString(hash_file('sha256', $archive), 'unreadable archive');
$releaseId = asString($plan->release['id'] ?? null, 'missing release id');
$size = filesize($archive);
check(is_int($size), 'unreadable archive size');
$envelope = $keys->signEnvelope('release', [
    'format' => 'release.v1', 'issuer' => $key['issuer'], 'kid' => $key['kid'],
    'product' => $product, 'profile' => $plan->profile, 'releaseId' => $releaseId,
    'sequence' => match ($releaseId) {
        'b0' => 1, 'b1' => 2,
        default => throw new \RuntimeException("unexpected release id $releaseId"),
    },
    'sourceCommit' => $commit, ...$digests, 'platform' => $platform,
    'readRange' => [1, 2], 'writeRange' => [1, 2], 'artifactDigest' => $digest,
    'size' => $size, 'expandedSize' => $expanded, 'expiresAt' => '2027-12-31T23:59:59Z',
]);
$verifier = new EnvelopeVerifier($roots);
(new ReleaseVerifier($verifier))->verify($verifier->verify($envelope, VerificationPurpose::Release),
    new ReleaseExpectation($product, $plan->profile, $platform, new \DateTimeImmutable, desiredRelease: $releaseId));
check(file_put_contents("$out/manifest.json", $envelope) === strlen($envelope), 'manifest');
$checksum = "$digest  application.zip\n";
check(file_put_contents("$out/application.zip.sha256", $checksum) === strlen($checksum), 'digest');
