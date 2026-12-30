#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Verifies and syncs the 7 flat read-only upstream vendors inside extra/vendors/
 * against extra/manifest.json (zero Packagist, zero CI tokens required).
 *
 * Usage:
 *   php scripts/sync-vendors.php --verify [--root=<dir>] [--manifest=<path>]
 *   php scripts/sync-vendors.php [--root=<dir>] [--manifest=<path>] [--packman-dir=<dir>] [--azguard-dir=<dir>] [--chatom-dir=<dir>] [--vaulter-dir=<dir>] [--tenant-dir=<dir>] [--commerz-dir=<dir>] [--themeon-dir=<dir>]
 */
$defaultRoot = dirname(__DIR__);
$opts = getopt('', [
    'verify',
    'root:',
    'manifest:',
    'packman-dir:',
    'azguard-dir:',
    'chatom-dir:',
    'vaulter-dir:',
    'tenant-dir:',
    'commerz-dir:',
    'themeon-dir:',
]);

$root = isset($opts['root']) && is_string($opts['root'])
    ? rtrim($opts['root'], '/')
    : $defaultRoot;
$manifestPath = isset($opts['manifest']) && is_string($opts['manifest'])
    ? $opts['manifest']
    : $root.'/extra/manifest.json';

if (! is_file($manifestPath)) {
    fwrite(STDERR, "Missing manifest: {$manifestPath}\n");
    exit(1);
}

/** @var array<string, mixed> $manifest */
$manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

if (array_key_exists('verify', $opts)) {
    exit(verifyVendors($root, $manifest));
}

/** @var array<string, string> $packageMap */
$packageMap = $manifest['rewrite']['packages'] ?? [];
uksort($packageMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

/** @var array<string, string> $pluginIdMap */
$pluginIdMap = $manifest['rewrite']['plugin_ids'] ?? [];
$sourceRewriteMap = array_merge($packageMap, $pluginIdMap);
uksort($sourceRewriteMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

$tmpBase = sys_get_temp_dir().'/flexcms-vendor-sync-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($tmpBase, 0700, true);

try {
    /** @var array<string, array<string, mixed>> $vendors */
    $vendors = $manifest['vendors'] ?? [];

    foreach (['packman', 'azguard', 'chatom', 'vaulter', 'tenant'] as $vendorName) {
        $optKey = $vendorName.'-dir';
        if (! isset($opts[$optKey]) || ! is_string($opts[$optKey])) {
            continue;
        }
        $srcDir = rtrim($opts[$optKey], '/');
        if (! isset($vendors[$vendorName])) {
            throw new RuntimeException("Vendor missing from manifest: {$vendorName}");
        }
        $vSpec = $vendors[$vendorName];
        $subdir = (string) $vSpec['subdir'];
        $stage = $tmpBase.'/'.$vendorName;
        $export = $tmpBase.'/'.$vendorName.'-src';
        mkdir($export, 0755, true);
        $tar = $tmpBase.'/'.$vendorName.'.tar';
        $ref = (string) $vSpec['commit'];
        runCmd(['git', '-C', $srcDir, 'archive', '--format=tar', '-o', $tar, $ref]);
        runCmd(['tar', '-xf', $tar, '-C', $export]);
        $license = $export.'/LICENSE';
        if (! is_file($license)) {
            throw new RuntimeException("Missing LICENSE in {$vendorName}@{$ref}");
        }
        $digests = [];
        foreach ($vSpec['packages'] as $dirName => $canonicalName) {
            $pkgSrc = $export.'/'.$subdir.'/'.$dirName;
            if (! is_dir($pkgSrc) || ! is_file($pkgSrc.'/composer.json')) {
                throw new RuntimeException("Missing {$vendorName} package: {$dirName}");
            }
            $pkgDst = $stage.'/'.$subdir.'/'.$dirName;
            mkdir($pkgDst, 0755, true);
            copyPackageRuntime($pkgSrc, $pkgDst, $license);
            rewriteVendorComposer($pkgDst.'/composer.json', (string) $canonicalName, $packageMap);
            rewriteVendorSource($pkgDst, $sourceRewriteMap);
            $digests[(string) $canonicalName] = computeTreeDigest($pkgDst);
        }
        copy($license, $stage.'/LICENSE');
        $dst = $root.'/extra/vendors/'.$vendorName;
        if (is_dir($dst)) {
            removeDir($dst);
        }
        if (! is_dir(dirname($dst))) {
            mkdir(dirname($dst), 0755, true);
        }
        moveDir($stage, $dst);
        ksort($digests);
        $manifest['vendors'][$vendorName]['digests'] = $digests;
        echo "    Synced {$vendorName}@".substr($ref, 0, 12).' ('.count($digests)." packages)\n";
    }

    if (isset($opts['commerz-dir']) && is_string($opts['commerz-dir'])) {
        $commerzDir = rtrim($opts['commerz-dir'], '/');
        $commerzSpec = $vendors['commerz'];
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
            rewriteVendorComposer($dst.'/composer.json', (string) $canonicalName, $packageMap);
            rewriteVendorSource($dst, $sourceRewriteMap);
            $commerzDigests[(string) $canonicalName] = computeTreeDigest($dst);
        }
        copy($commerzLicense, $commerzStage.'/LICENSE');
        $commerzDst = $root.'/extra/vendors/commerz';
        if (is_dir($commerzDst)) {
            removeDir($commerzDst);
        }
        moveDir($commerzStage, $commerzDst);
        ksort($commerzDigests);
        $manifest['vendors']['commerz']['digests'] = $commerzDigests;
        echo '    Synced commerz@'.substr($commerzRef, 0, 12).' ('.count($commerzDigests)." packages)\n";
    }

    if (isset($opts['themeon-dir']) && is_string($opts['themeon-dir'])) {
        $themeonDir = rtrim($opts['themeon-dir'], '/');
        $themeSpec = $vendors['themeply'];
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
        echo '    Synced themeply@'.substr($themeRef, 0, 12)." (reset.css verified)\n";
    }

    file_put_contents(
        $manifestPath,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );
    echo "==> Updated {$manifestPath}\n";
} finally {
    removeDir($tmpBase);
}

exit(verifyVendors($root, $manifest));

/** @param array<string, mixed> $manifest */
function verifyVendors(string $root, array $manifest): int
{
    $errors = [];

    $expectedVendors = ['azguard', 'chatom', 'commerz', 'packman', 'tenant', 'themeply', 'vaulter'];
    $extraDir = $root.'/extra';
    if (! is_dir($extraDir)) {
        $errors[] = "Missing extra directory: {$extraDir}";
    } else {
        $entries = scandir($extraDir);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if ($entry !== 'vendors' && $entry !== 'manifest.json') {
                    $errors[] = "Unexpected entry inside extra/: {$entry}";
                }
            }
        }
    }

    $vendors = $manifest['vendors'] ?? null;
    if (! is_array($vendors)) {
        $errors[] = 'Manifest missing top-level vendors map';
    } else {
        $actualVendorKeys = array_keys($vendors);
        sort($actualVendorKeys, SORT_STRING);
        if ($actualVendorKeys !== $expectedVendors) {
            $errors[] = 'Manifest vendors mismatch: expected ['.implode(', ', $expectedVendors).'], got ['.implode(', ', $actualVendorKeys).']';
        }

        if (! is_file($root.'/extra/vendors/packman/packages/plugins/composer.json')) {
            $errors[] = 'Missing required packman/packages/plugins/composer.json';
        }

        foreach (['packman', 'azguard', 'chatom', 'vaulter', 'tenant', 'commerz'] as $vRepo) {
            if (! isset($vendors[$vRepo]) || ! is_array($vendors[$vRepo])) {
                continue;
            }
            $vSpec = $vendors[$vRepo];
            $subdir = (string) ($vSpec['subdir'] ?? 'packages');
            foreach ($vSpec['packages'] ?? [] as $dirName => $canonicalName) {
                $dir = $root.'/extra/vendors/'.$vRepo.'/'.$subdir.'/'.$dirName;
                $expectedDigest = isset($vSpec['digests'][$canonicalName]) && is_string($vSpec['digests'][$canonicalName])
                    ? $vSpec['digests'][$canonicalName]
                    : null;
                checkPackage($dir, (string) $canonicalName, $expectedDigest, $errors);
            }
        }

        if (isset($vendors['themeply']) && is_array($vendors['themeply'])) {
            $theme = $vendors['themeply'];
            $themeDir = $root.'/extra/vendors/themeply';
            if (! is_dir($themeDir)) {
                $errors[] = "Missing Themeply dir: {$themeDir}";
            } else {
                $actualTree = computeTreeDigest($themeDir);
                if ($actualTree !== ($theme['treeDigest'] ?? null)) {
                    $expectedTree = is_string($theme['treeDigest'] ?? null) ? $theme['treeDigest'] : '';
                    $errors[] = "Themeply tree digest mismatch: expected {$expectedTree}, got {$actualTree}";
                }
                $resetFile = $themeDir.'/packages/css/dist/reset.css';
                $resetSha = is_file($resetFile) ? hash_file('sha256', $resetFile) : '';
                if ($resetSha !== ($theme['entrySha256'] ?? null)) {
                    $errors[] = 'Themeply reset.css SHA-256 mismatch';
                }
                $lockFile = $themeDir.'/pnpm-lock.yaml';
                $lockSha = is_file($lockFile) ? hash_file('sha256', $lockFile) : '';
                if ($lockSha !== ($theme['lockSha256'] ?? null)) {
                    $errors[] = 'Themeply pnpm-lock.yaml SHA-256 mismatch';
                }
            }
        }
    }

    if ($errors !== []) {
        fwrite(STDERR, "Vendor verification FAILED:\n - ".implode("\n - ", $errors)."\n");

        return 1;
    }

    echo "OK: All 7 read-only vendors verified (packman, azguard, chatom, vaulter, tenant, commerz, themeply; packman/plugins present; zero nested legacy directories).\n";

    return 0;
}

/** @param list<string> $errors */
function checkPackage(string $dir, string $canonicalName, ?string $expectedDigest, array &$errors): void
{
    if (! is_dir($dir) || ! is_file($dir.'/composer.json')) {
        $errors[] = "Missing vendor package: {$canonicalName} ({$dir})";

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
        $expectedLabel = $expectedDigest ?? 'null';
        $errors[] = "Digest mismatch for {$canonicalName}: expected {$expectedLabel}, got {$actual}";
    }
}

/** @param array<string, string> $packageMap */
function rewriteVendorComposer(string $path, string $canonicalName, array $packageMap): void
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
function rewriteVendorSource(string $pkgDir, array $packageMap): void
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
