#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Embeds CoreX (with its extra/vendors/), Commerz, and pre-built Themeply CSS
 * physically inside extra/ for 100% offline, token-free CI & release builds.
 *
 * Usage:
 *   php scripts/sync-corex.php [--corex-dir=<dir>] [--commerz-dir=<dir>] [--themeon-dir=<dir>] [--verify]
 */
$root = dirname(__DIR__);
$manifestPath = $root.'/extra/manifest.json';

if (! is_file($manifestPath)) {
    fwrite(STDERR, "Missing manifest: {$manifestPath}\n");
    exit(1);
}

/** @var array<string, mixed> $manifest */
$manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$opts = getopt('', ['corex-dir:', 'commerz-dir:', 'themeon-dir:', 'verify']);

/** @var array<string, string> $packageMap */
$packageMap = $manifest['rewrite']['packages'];
uksort($packageMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

if (array_key_exists('verify', $opts)) {
    exit(verifyEmbedded($root, $manifest));
}

$corexDir = isset($opts['corex-dir']) && is_string($opts['corex-dir'])
    ? rtrim($opts['corex-dir'], '/')
    : dirname($root).'/packages/corex';
$commerzDir = isset($opts['commerz-dir']) && is_string($opts['commerz-dir'])
    ? rtrim($opts['commerz-dir'], '/')
    : dirname($root).'/packages/commerz';
$themeonDir = isset($opts['themeon-dir']) && is_string($opts['themeon-dir'])
    ? rtrim($opts['themeon-dir'], '/')
    : dirname($root).'/packages/themeon';

$tmpBase = sys_get_temp_dir().'/flexcms-sync-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($tmpBase, 0700, true);

try {
    // 1. Sync CoreX runtime packages + CoreX extra/vendors/
    echo "==> Embedding CoreX from {$corexDir}\n";
    if (! is_dir($corexDir.'/packages') || ! is_file($corexDir.'/extra/vendors/manifest.json')) {
        throw new RuntimeException("Invalid CoreX source dir: {$corexDir}");
    }
    $corexSha = is_dir($corexDir.'/.git')
        ? trim(runCmd(['git', '-C', $corexDir, 'rev-parse', 'HEAD']))
        : 'local';

    $corexStage = $tmpBase.'/corex';
    mkdir($corexStage.'/packages', 0755, true);
    $corexLicense = $corexDir.'/LICENSE';
    $corexDigests = [];
    /** @var array<string, string> $corexPackages */
    $corexPackages = $manifest['corex']['packages'];
    foreach ($corexPackages as $dirName => $canonicalName) {
        $src = $corexDir.'/packages/'.$dirName;
        if (! is_dir($src) || ! is_file($src.'/composer.json')) {
            throw new RuntimeException("Missing CoreX package: {$src}");
        }
        $dst = $corexStage.'/packages/'.$dirName;
        mkdir($dst, 0755, true);
        copyPackageRuntime($src, $dst, $corexLicense);
        $corexDigests[$canonicalName] = computeTreeDigest($dst);
    }

    // Copy CoreX's entire vendored ecosystem tree verbatim.
    copyDir($corexDir.'/extra/vendors', $corexStage.'/extra/vendors');
    copy($corexLicense, $corexStage.'/LICENSE');

    $corexVendorManifest = json_decode((string) file_get_contents($corexStage.'/extra/vendors/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $corexVendorSummary = [];
    foreach ($corexVendorManifest['vendors'] as $vRepo => $vSpec) {
        $corexVendorSummary[$vRepo] = [
            'commit' => $vSpec['commit'],
            'version' => $vSpec['version'],
            'license' => $vSpec['license'],
            'subdir' => $vSpec['subdir'],
            'packages' => $vSpec['packages'],
            'digests' => $vSpec['digests'],
        ];
    }

    $corexDst = $root.'/extra/corex';
    if (is_dir($corexDst)) {
        removeDir($corexDst);
    }
    moveDir($corexStage, $corexDst);
    ksort($corexDigests);
    $manifest['corex']['commit'] = $corexSha;
    $manifest['corex']['digests'] = $corexDigests;
    $manifest['corex']['vendors'] = $corexVendorSummary;
    echo '    Embedded CoreX@'.substr($corexSha, 0, 12).' ('.count($corexDigests).' corex packages + '.count($corexVendorSummary)." upstream vendors)\n";

    // 2. Sync Commerz runtime packages with canonical rewrite
    echo "==> Embedding Commerz from {$commerzDir}\n";
    $commerzSpec = $manifest['vendors']['commerz'];
    $commerzRef = (string) $commerzSpec['commit'];
    $commerzStage = $tmpBase.'/commerz';
    $commerzExport = $tmpBase.'/commerz-src';
    mkdir($commerzExport, 0755, true);
    $commerzTar = $tmpBase.'/commerz.tar';
    runCmd(['git', '-C', $commerzDir, 'archive', '--format=tar', '-o', $commerzTar, $commerzRef]);
    runCmd(['tar', '-xf', $commerzTar, '-C', $commerzExport]);
    $commerzLicense = $commerzExport.'/LICENSE';
    if (! is_file($commerzLicense) || ! str_contains((string) file_get_contents($commerzLicense), 'MIT')) {
        throw new RuntimeException('Commerz LICENSE missing or not MIT');
    }

    $commerzDigests = [];
    foreach ($commerzSpec['packages'] as $dirName => $canonicalName) {
        $src = $commerzExport.'/'.$commerzSpec['subdir'].'/'.$dirName;
        if (! is_dir($src) || ! is_file($src.'/composer.json')) {
            throw new RuntimeException("Missing Commerz package: {$dirName}");
        }
        $dst = $commerzStage.'/'.$commerzSpec['subdir'].'/'.$dirName;
        mkdir($dst, 0755, true);
        copyPackageRuntime($src, $dst, $commerzLicense);
        rewriteCommerzComposer($dst.'/composer.json', $canonicalName, $packageMap);
        rewriteCommerzSource($dst, $packageMap);
        $commerzDigests[$canonicalName] = computeTreeDigest($dst);
    }
    copy($commerzLicense, $commerzStage.'/LICENSE');

    $commerzDst = $root.'/extra/vendors/commerz';
    if (is_dir($commerzDst)) {
        removeDir($commerzDst);
    }
    if (! is_dir(dirname($commerzDst))) {
        mkdir(dirname($commerzDst), 0755, true);
    }
    moveDir($commerzStage, $commerzDst);
    ksort($commerzDigests);
    $manifest['vendors']['commerz']['digests'] = $commerzDigests;
    echo '    Embedded Commerz@'.substr($commerzRef, 0, 12).' ('.count($commerzDigests)." packages)\n";

    // 3. Embed pre-built verified @themeply/css (matching profiles/theme.json)
    echo "==> Embedding Themeply CSS from {$themeonDir}\n";
    $themeSpec = $manifest['vendors']['themeply'];
    $themeRef = (string) $themeSpec['commit'];
    $themeStage = $tmpBase.'/themeply';
    mkdir($themeStage.'/packages/css', 0755, true);

    $lockBytes = runCmd(['git', '-C', $themeonDir, 'show', $themeRef.':pnpm-lock.yaml']);
    if (hash('sha256', $lockBytes) !== $themeSpec['lockSha256']) {
        throw new RuntimeException('Themeply pnpm-lock.yaml SHA-256 mismatch at '.$themeRef);
    }
    file_put_contents($themeStage.'/pnpm-lock.yaml', $lockBytes);

    $themeLicense = runCmd(['git', '-C', $themeonDir, 'show', $themeRef.':LICENSE']);
    if (! str_contains($themeLicense, 'MIT')) {
        throw new RuntimeException('Themeply LICENSE is not MIT');
    }
    file_put_contents($themeStage.'/LICENSE', $themeLicense);

    $pkgJson = runCmd(['git', '-C', $themeonDir, 'show', $themeRef.':packages/css/package.json']);
    file_put_contents($themeStage.'/packages/css/package.json', $pkgJson);

    // Copy pre-built dist from local themeon checkout or FlexCMS fixture fallback.
    $distSrc = is_dir($themeonDir.'/packages/css/dist')
        ? $themeonDir.'/packages/css/dist'
        : $root.'/tests/Fixtures/themeply/packages/css/dist';
    if (! is_file($distSrc.'/reset.css')) {
        throw new RuntimeException("Missing pre-built Themeply reset.css in {$distSrc}");
    }
    copyDir($distSrc, $themeStage.'/packages/css/dist');

    $resetSha = hash_file('sha256', $themeStage.'/packages/css/dist/reset.css');
    if ($resetSha !== $themeSpec['entrySha256']) {
        throw new RuntimeException("Themeply reset.css SHA-256 mismatch: got {$resetSha}");
    }

    $themeDst = $root.'/extra/vendors/themeply';
    if (is_dir($themeDst)) {
        removeDir($themeDst);
    }
    moveDir($themeStage, $themeDst);
    $manifest['vendors']['themeply']['treeDigest'] = computeTreeDigest($themeDst);
    echo '    Embedded Themeply@'.substr($themeRef, 0, 12)." (reset.css verified)\n";

    file_put_contents(
        $manifestPath,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );
    echo "==> Updated {$manifestPath}\n";
} finally {
    removeDir($tmpBase);
}

exit(verifyEmbedded($root, $manifest));

/** @param array<string, mixed> $manifest */
function verifyEmbedded(string $root, array $manifest): int
{
    $errors = [];

    // Verify CoreX packages
    foreach ($manifest['corex']['packages'] as $dirName => $canonicalName) {
        $dir = $root.'/extra/corex/packages/'.$dirName;
        checkPackage($dir, (string) $canonicalName, $manifest['corex']['digests'][$canonicalName] ?? null, $errors);
    }

    // Verify CoreX's vendored ecosystem
    foreach ($manifest['corex']['vendors'] as $vRepo => $vSpec) {
        foreach ($vSpec['packages'] as $dirName => $canonicalName) {
            $dir = $root.'/extra/corex/extra/vendors/'.$vRepo.'/'.$vSpec['subdir'].'/'.$dirName;
            checkPackage($dir, (string) $canonicalName, $vSpec['digests'][$canonicalName] ?? null, $errors);
        }
    }

    // Verify Commerz
    $cmz = $manifest['vendors']['commerz'];
    foreach ($cmz['packages'] as $dirName => $canonicalName) {
        $dir = $root.'/extra/vendors/commerz/'.$cmz['subdir'].'/'.$dirName;
        checkPackage($dir, (string) $canonicalName, $cmz['digests'][$canonicalName] ?? null, $errors);
    }

    // Verify Themeply
    $theme = $manifest['vendors']['themeply'];
    $themeDir = $root.'/extra/vendors/themeply';
    if (! is_dir($themeDir)) {
        $errors[] = "Missing Themeply dir: {$themeDir}";
    } else {
        $actualTree = computeTreeDigest($themeDir);
        if ($actualTree !== ($theme['treeDigest'] ?? null)) {
            $errors[] = "Themeply tree digest mismatch: expected {$theme['treeDigest']}, got {$actualTree}";
        }
        $resetSha = is_file($themeDir.'/packages/css/dist/reset.css')
            ? hash_file('sha256', $themeDir.'/packages/css/dist/reset.css')
            : '';
        if ($resetSha !== ($theme['entrySha256'] ?? null)) {
            $errors[] = 'Themeply reset.css SHA-256 mismatch';
        }
    }

    if ($errors !== []) {
        fwrite(STDERR, "Embedded verification FAILED:\n - ".implode("\n - ", $errors)."\n");

        return 1;
    }

    echo "OK: All embedded CoreX, Packman, AzGuard, Chatom, Vaulter, Tenant, Commerz, and Themeply packages verified (zero axiomasoft/axioma-studio package names).\n";

    return 0;
}

/** @param list<string> $errors */
function checkPackage(string $dir, string $canonicalName, ?string $expectedDigest, array &$errors): void
{
    if (! is_dir($dir) || ! is_file($dir.'/composer.json')) {
        $errors[] = "Missing embedded package: {$canonicalName} ({$dir})";

        return;
    }
    $raw = (string) file_get_contents($dir.'/composer.json');
    if (preg_match('/axiomasoft\/|axioma-studio\//i', $raw) === 1) {
        $errors[] = "Forbidden vendor prefix in {$dir}/composer.json";
    }
    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    if (($data['name'] ?? null) !== $canonicalName) {
        $errors[] = "Name mismatch in {$dir}/composer.json: expected {$canonicalName}, got ".json_encode($data['name'] ?? null);
    }
    $actual = computeTreeDigest($dir);
    if ($expectedDigest !== $actual) {
        $errors[] = "Digest mismatch for {$canonicalName}: expected {$expectedDigest}, got {$actual}";
    }
}

/** @param array<string, string> $packageMap */
function rewriteCommerzComposer(string $path, string $canonicalName, array $packageMap): void
{
    /** @var array<string, mixed> $data */
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $data['name'] = $canonicalName;
    unset($data['repositories'], $data['scripts'], $data['require-dev'], $data['homepage'], $data['support']);

    foreach (['require', 'suggest', 'conflict', 'provide', 'replace'] as $section) {
        if (! isset($data[$section]) || ! is_array($data[$section])) {
            continue;
        }
        $updated = [];
        foreach ($data[$section] as $pkg => $val) {
            $k = (string) $pkg;
            if ($section === 'replace' && preg_match('/^(?:axiomasoft|axioma-studio)\//i', $k) === 1) {
                continue;
            }
            $nk = $packageMap[$k] ?? $k;
            if (is_string($val)) {
                $val = strtr($val, $packageMap);
            }
            $updated[$nk] = $val;
        }
        if ($updated === []) {
            unset($data[$section]);
        } else {
            $data[$section] = $updated;
        }
    }

    if (isset($data['description']) && is_string($data['description'])) {
        $data['description'] = strtr($data['description'], $packageMap);
    }
    if (isset($data['extra']) && is_array($data['extra'])) {
        array_walk_recursive($data['extra'], static function (mixed &$value) use ($packageMap): void {
            if (is_string($value)) {
                $value = strtr($value, $packageMap);
            }
        });
        unset($data['extra']['branch-alias']);
    }

    $data['license'] = 'MIT';
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}

/** @param array<string, string> $packageMap */
function rewriteCommerzSource(string $pkgDir, array $packageMap): void
{
    foreach (['src', 'config', 'resources', 'database'] as $sub) {
        $dir = $pkgDir.'/'.$sub;
        if (! is_dir($dir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }
            if (! in_array(strtolower($file->getExtension()), ['php', 'json', 'neon'], true)) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $original = $content;
            $content = str_replace("str_starts_with(\$set->package, 'axiomasoft/commerz')", "str_starts_with(\$set->package, 'commerz/')", $content);
            $content = strtr($content, $packageMap);
            $content = (string) preg_replace('#(?<!github\.com/)axiomasoft/(?=[a-z0-9-]+)#i', '', $content);
            $content = (string) preg_replace('#(?<!github\.com/)axioma-studio/(?=[a-z0-9-]+)#i', '', $content);
            if ($content !== $original) {
                file_put_contents($file->getPathname(), $content);
            }
        }
    }
}

function copyPackageRuntime(string $src, string $dst, string $rootLicense): void
{
    foreach (['composer.json', 'LICENSE', 'extension.neon'] as $file) {
        if (is_file($src.'/'.$file)) {
            copy($src.'/'.$file, $dst.'/'.$file);
        }
    }
    if (! is_file($dst.'/LICENSE')) {
        copy($rootLicense, $dst.'/LICENSE');
    }
    foreach (['src', 'config', 'database', 'resources', 'routes', 'stubs', 'bin', 'fixtures'] as $dir) {
        if (is_dir($src.'/'.$dir)) {
            copyDir($src.'/'.$dir, $dst.'/'.$dir);
        }
    }
}

function copyDir(string $src, string $dst): void
{
    if (! is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $target = $dst.'/'.$rel;
        if ($item->isLink()) {
            throw new RuntimeException("Refusing to copy symlink: {$item->getPathname()}");
        }
        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            copy($item->getPathname(), $target);
            chmod($target, ($item->getPerms() & 0111) !== 0 ? 0755 : 0644);
        }
    }
}

function computeTreeDigest(string $dir): string
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        $files[$rel] = hash_file('sha256', $file->getPathname());
    }
    ksort($files, SORT_STRING);

    return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
}

function moveDir(string $src, string $dst): void
{
    if (@rename($src, $dst)) {
        return;
    }
    copyDir($src, $dst);
    removeDir($src);
}

function removeDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

/** @param list<string> $cmd */
function runCmd(array $cmd): string
{
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to execute: '.implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException('Command failed ('.$code.'): '.implode(' ', $cmd)."\n{$err}");
    }

    return $out;
}
