<?php

declare(strict_types=1);

namespace Packman\DevTools\Split;

use Packman\Attributes\Api;
use Packman\DevTools\Gates\Runner\PackmanManifestReader;

/**
 * Verifies package composer.json constraints satisfy root compatibility.json PHP/Laravel matrix declarations.
 */
#[Api(since: '1.0')]
final readonly class CompatibilityMatrixChecker
{
    public function __construct(
        private PackmanManifestReader $manifestReader = new PackmanManifestReader,
    ) {}

    /** @return array{ok: bool, diagnostics: list<string>, checked: int} */
    public function check(string $rootPath): array
    {
        $root = rtrim($rootPath, '/');
        $matrixPath = $root.'/compatibility.json';

        if (! is_file($matrixPath)) {
            return ['ok' => false, 'diagnostics' => ["Missing compatibility matrix file: {$matrixPath}"], 'checked' => 0];
        }

        $raw = file_get_contents($matrixPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            return ['ok' => false, 'diagnostics' => ['Invalid JSON in compatibility.json'], 'checked' => 0];
        }

        $config = $this->manifestReader->read($root);
        $diagnostics = [];
        $checked = 0;

        $expectedPhp = is_string($decoded['php'] ?? null)
            ? $decoded['php']
            : (is_array($decoded['php'] ?? null) ? implode('|', array_map(static fn (mixed $v): string => (is_string($v) || is_int($v)) ? (string) $v : '', $decoded['php'])) : $config->php);

        foreach ($config->packages as $package) {
            $checked++;
            $composerPath = $root.'/'.trim($package->path, '/').'/composer.json';

            if (! is_file($composerPath)) {
                $diagnostics[] = "[{$package->name}] Missing composer.json at {$package->path}/composer.json.";

                continue;
            }

            $pkgRaw = file_get_contents($composerPath);
            $pkgComposer = is_string($pkgRaw) ? json_decode($pkgRaw, true) : null;

            if (! is_array($pkgComposer)) {
                $diagnostics[] = "[{$package->name}] Invalid composer.json syntax.";

                continue;
            }

            $require = is_array($pkgComposer['require'] ?? null) ? $pkgComposer['require'] : [];
            $phpConstraint = $require['php'] ?? null;

            if (! is_string($phpConstraint) || trim($phpConstraint) === '') {
                $diagnostics[] = "[{$package->name}] Missing require.php constraint (expected compatibility with {$expectedPhp}).";
            } elseif (! $this->satisfiesExpectedConstraint($phpConstraint, $expectedPhp)) {
                $diagnostics[] = "[{$package->name}] Incompatible require.php constraint '{$phpConstraint}' (expected compatibility with '{$expectedPhp}').";
            }
        }

        $artifacts = $decoded['artifacts'] ?? null;

        if (is_array($artifacts)) {
            foreach ($artifacts as $artifact) {
                if (! is_array($artifact)) {
                    continue;
                }

                $artPath = is_string($artifact['path'] ?? null) ? $artifact['path'] : '';

                if ($artPath === '') {
                    continue;
                }

                $checked++;
                $fullArt = $root.'/'.ltrim($artPath, '/');

                if (! is_file($fullArt)) {
                    $diagnostics[] = "Compatibility artifact missing: {$artPath}";

                    continue;
                }

                $artRaw = file_get_contents($fullArt);
                $artDecoded = is_string($artRaw) ? json_decode($artRaw, true) : null;

                if (! is_array($artDecoded)) {
                    $diagnostics[] = "Compatibility artifact contains invalid JSON: {$artPath}";
                }
            }
        }

        return [
            'ok' => $diagnostics === [],
            'diagnostics' => $diagnostics,
            'checked' => $checked,
        ];
    }

    private function satisfiesExpectedConstraint(string $packageConstraint, string $expectedConstraint): bool
    {
        if (trim($expectedConstraint) === '') {
            return true;
        }

        $expectedIntervals = $this->parseConstraintIntervals($expectedConstraint);
        $packageIntervals = $this->parseConstraintIntervals($packageConstraint);

        if ($expectedIntervals === null || $packageIntervals === null || $expectedIntervals === [] || $packageIntervals === []) {
            return false;
        }

        foreach ($expectedIntervals as [$expectedMin, $expectedMax]) {
            $covered = array_any(
                $packageIntervals,
                static fn (array $pkg): bool => $pkg[0] <= $expectedMin && $pkg[1] >= $expectedMax,
            );

            if (! $covered) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parses a Composer version constraint string into sorted, merged half-open intervals [min, max).
     *
     * @return list<array{0: int, 1: int}>|null
     */
    private function parseConstraintIntervals(string $constraint): ?array
    {
        $branches = preg_split('/\s*\|\|?\s*/', trim($constraint));

        if (! is_array($branches) || $branches === []) {
            return null;
        }

        /** @var list<array{0: int, 1: int}> $intervals */
        $intervals = [];

        foreach ($branches as $branch) {
            $branch = trim($branch);

            if ($branch === '') {
                return null;
            }

            $interval = $this->parseAndBranch($branch);

            if ($interval === null) {
                return null;
            }

            if ($interval[0] < $interval[1]) {
                $intervals[] = $interval;
            }
        }

        if ($intervals === []) {
            return [];
        }

        usort($intervals, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        /** @var list<array{0: int, 1: int}> $merged */
        $merged = [$intervals[0]];

        for ($i = 1, $count = count($intervals); $i < $count; $i++) {
            $lastIndex = count($merged) - 1;

            if ($intervals[$i][0] <= $merged[$lastIndex][1]) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $intervals[$i][1]);
            } else {
                $merged[] = $intervals[$i];
            }
        }

        return $merged;
    }

    /** @return array{0: int, 1: int}|null */
    private function parseAndBranch(string $branch): ?array
    {
        if (preg_match('/\A([vV]?\d+(?:\.\d+){0,2})\s+-\s+([vV]?\d+(?:\.\d+){0,2})\z/', $branch, $hyphen) === 1) {
            $low = $this->parseSingleComparator('>='.$hyphen[1]);
            $high = $this->parseSingleComparator('<='.$hyphen[2]);

            if ($low === null || $high === null) {
                return null;
            }

            return [max($low[0], $high[0]), min($low[1], $high[1])];
        }

        $normalized = preg_replace('/(>=|<=|==|!=|[<>=\^~])\s+/', '$1', $branch);
        $tokens = preg_split('/[\s,]+/', trim((string) $normalized));

        if (! is_array($tokens) || $tokens === []) {
            return null;
        }

        $min = 0;
        $max = PHP_INT_MAX;

        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }

            $parsed = $this->parseSingleComparator($token);

            if ($parsed === null) {
                return null;
            }

            $min = max($min, $parsed[0]);
            $max = min($max, $parsed[1]);
        }

        return [$min, $max];
    }

    /** @return array{0: int, 1: int}|null */
    private function parseSingleComparator(string $token): ?array
    {
        if (in_array($token, ['*', 'x', 'X'], true)) {
            return [0, PHP_INT_MAX];
        }

        if (preg_match('/\A[vV]?(\d+)\.(?:\*|x|X)(?:\.(?:\*|x|X))?\z/', $token, $m) === 1) {
            $major = (int) $m[1];

            return [$this->encodeVersion($major, 0, 0), $this->encodeVersion($major + 1, 0, 0)];
        }

        if (preg_match('/\A[vV]?(\d+)\.(\d+)\.(?:\*|x|X)\z/', $token, $m) === 1) {
            $major = (int) $m[1];
            $minor = (int) $m[2];

            return [$this->encodeVersion($major, $minor, 0), $this->encodeVersion($major, $minor + 1, 0)];
        }

        if (preg_match('/\A(>=|<=|==|[<>=\^~])?[vV]?(\d+)(?:\.(\d+))?(?:\.(\d+))?\z/', $token, $m) !== 1) {
            return null;
        }

        $op = $m[1];
        $major = (int) $m[2];
        $hasMinor = isset($m[3]) && $m[3] !== '';
        $hasPatch = isset($m[4]);
        $minor = $hasMinor ? (int) $m[3] : 0;
        $patch = $hasPatch ? (int) $m[4] : 0;
        $base = $this->encodeVersion($major, $minor, $patch);

        return match ($op) {
            '>=' => [$base, PHP_INT_MAX],
            '>' => [$base + 1, PHP_INT_MAX],
            '<' => [0, $base],
            '<=' => [
                0,
                $hasPatch
                    ? $base + 1
                    : ($hasMinor ? $this->encodeVersion($major, $minor + 1, 0) : $this->encodeVersion($major + 1, 0, 0)),
            ],
            '^' => [
                $base,
                $major > 0
                    ? $this->encodeVersion($major + 1, 0, 0)
                    : ($minor > 0 ? $this->encodeVersion(0, $minor + 1, 0) : ($hasPatch ? $this->encodeVersion(0, 0, $patch + 1) : $this->encodeVersion(1, 0, 0))),
            ],
            '~' => [
                $base,
                $hasPatch
                    ? $this->encodeVersion($major, $minor + 1, 0)
                    : $this->encodeVersion($major + 1, 0, 0),
            ],
            default => [
                $base,
                $hasPatch
                    ? $base + 1
                    : ($hasMinor ? $this->encodeVersion($major, $minor + 1, 0) : $this->encodeVersion($major + 1, 0, 0)),
            ],
        };
    }

    private function encodeVersion(int $major, int $minor, int $patch): int
    {
        return ($major * 1_000_000) + ($minor * 1_000) + $patch;
    }
}
