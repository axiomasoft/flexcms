<?php

declare(strict_types=1);

namespace Flex\System\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Recovery\Data\RecoveryIntent;
use Flex\System\Recovery\Data\RestoreEvidence;
use Flex\System\Release\Data\ReleaseIntent;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\TrustRoots;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Strict JSON and key-file loader shared by operator recovery/release CLI commands.
 */
#[Internal]
final class OperatorJsonInput
{
    /** @return array<string, mixed> */
    public static function readJsonObject(string $path, string $label): array
    {
        if ($path === '' || is_link($path) || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Invalid {$label} file path '{$path}'.");
        }

        $raw = file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException("Unable to read {$label} JSON from '{$path}'.");
        }

        $decoded = CanonicalJson::decodeStrict($raw);
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("Expected {$label} file '{$path}' to contain a JSON object.");
        }

        /** @var array<string, mixed> $map */
        $map = [];
        foreach ($decoded as $k => $v) {
            $map[(string) $k] = $v;
        }

        return $map;
    }

    public static function loadTrustRoots(?string $overridePath, DeploymentOptions $deployment): TrustRoots
    {
        $path = $overridePath !== null && $overridePath !== '' ? $overridePath : $deployment->trustRootsFile();
        if ($path === null || $path === '') {
            throw new InvalidArgumentException('Trust roots path is required (pass --trust-roots or configure deployment trust roots).');
        }

        $map = self::readJsonObject($path, 'trust roots');

        return TrustRoots::fromArray($map);
    }

    public static function readJournalKey(string $path): string
    {
        if ($path === '' || is_link($path) || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Invalid journal key file path '{$path}'.");
        }

        $raw = file_get_contents($path);
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Unable to read journal key file.');
        }

        if (strlen($raw) === 32) {
            return $raw;
        }

        $trimmed = trim($raw);
        if (preg_match('/\A[0-9a-fA-F]{64}\z/', $trimmed) === 1) {
            $decoded = hex2bin($trimmed);
            if (is_string($decoded) && strlen($decoded) === 32) {
                return $decoded;
            }
        }

        throw new InvalidArgumentException('Journal key file must contain 32 raw bytes or 64 hex characters.');
    }

    /** @param array<string, mixed> $data */
    public static function buildRecoveryIntent(array $data, TrustRoots $trustRoots): RecoveryIntent
    {
        $expectedObjectsRaw = $data['expectedObjects'] ?? [];
        if (! is_array($expectedObjectsRaw)) {
            throw new InvalidArgumentException('Field "expectedObjects" must be a JSON object mapping relative paths to SHA-256 digests.');
        }
        $expectedObjects = [];
        foreach ($expectedObjectsRaw as $relPath => $sha) {
            if (! is_string($relPath) || ! is_string($sha)) {
                throw new InvalidArgumentException('Each entry in "expectedObjects" must map a string path to a string SHA-256 digest.');
            }
            $expectedObjects[$relPath] = $sha;
        }

        return new RecoveryIntent(
            operationId: self::reqString($data, 'operationId'),
            installationId: self::reqString($data, 'installationId'),
            accountId: self::reqString($data, 'accountId'),
            product: self::reqString($data, 'product'),
            profile: self::reqString($data, 'profile'),
            backupId: self::reqString($data, 'backupId'),
            releaseId: self::reqString($data, 'releaseId'),
            manifestPath: self::reqString($data, 'manifestPath'),
            baseManifestPath: self::optString($data, 'baseManifestPath'),
            releaseTreeDir: self::reqString($data, 'releaseTreeDir'),
            expectedSchemaPlanDigest: self::reqString($data, 'expectedSchemaPlanDigest'),
            expectedEntitlementSequence: self::reqInt($data, 'expectedEntitlementSequence'),
            startLsn: self::reqString($data, 'startLsn'),
            secondOrderCommitLsn: self::reqString($data, 'secondOrderCommitLsn'),
            targetLsn: self::reqString($data, 'targetLsn'),
            archivedThroughLsn: self::reqString($data, 'archivedThroughLsn'),
            expectedTimeline: self::reqInt($data, 'expectedTimeline'),
            objectStoreRoot: self::reqString($data, 'objectStoreRoot'),
            expectedObjects: $expectedObjects,
            trustRoots: $trustRoots,
            platform: self::optPlatform($data),
            now: self::optNow($data),
            reservationFile: self::reqString($data, 'reservationFile'),
            isolated: self::optBool($data, 'isolated', true),
            externalTrafficDisabled: self::optBool($data, 'externalTrafficDisabled', true),
            autoSendPaused: self::optBool($data, 'autoSendPaused', true),
        );
    }

    /** @param array<string, mixed> $data */
    public static function buildRestoreEvidence(array $data): RestoreEvidence
    {
        return new RestoreEvidence(
            actualRestoredLsn: self::reqString($data, 'actualRestoredLsn'),
            actualTimeline: self::reqInt($data, 'actualTimeline'),
            walContinuous: self::reqBool($data, 'walContinuous'),
            appClusterSystemId: self::reqString($data, 'appClusterSystemId'),
            controlClusterSystemId: self::reqString($data, 'controlClusterSystemId'),
            actualSchemaPlanDigest: self::reqString($data, 'actualSchemaPlanDigest'),
            actualEntitlementSequence: self::reqInt($data, 'actualEntitlementSequence'),
            restoredRestrictionPosition: self::reqInt($data, 'restoredRestrictionPosition'),
            restoredRestrictionDigest: self::reqString($data, 'restoredRestrictionDigest'),
            restoreEpochBefore: self::reqString($data, 'restoreEpochBefore'),
            walGapSegment: self::optString($data, 'walGapSegment'),
        );
    }

    /** @param array<string, mixed> $data */
    public static function buildReleaseIntent(array $data, TrustRoots $trustRoots): ReleaseIntent
    {
        $requiredChecksRaw = $data['requiredCompatibilityChecks'] ?? null;
        if ($requiredChecksRaw === null) {
            $requiredChecks = [
                'read_n_minus_1',
                'write_n_minus_1',
                'stored_outcome',
                'asset_versions',
                'inbox_compatibility',
            ];
        } else {
            if (! is_array($requiredChecksRaw) || ! array_is_list($requiredChecksRaw)) {
                throw new InvalidArgumentException('Field "requiredCompatibilityChecks" must be a JSON list of strings.');
            }
            $requiredChecks = [];
            foreach ($requiredChecksRaw as $item) {
                if (! is_string($item) || $item === '') {
                    throw new InvalidArgumentException('Field "requiredCompatibilityChecks" must contain non-empty strings.');
                }
                $requiredChecks[] = $item;
            }
        }

        return new ReleaseIntent(
            installationId: self::reqString($data, 'installationId'),
            operationId: self::reqString($data, 'operationId'),
            product: self::reqString($data, 'product'),
            profile: self::reqString($data, 'profile'),
            previousReleaseId: self::reqString($data, 'previousReleaseId'),
            previousManifestPath: self::reqString($data, 'previousManifestPath'),
            previousBaseManifestPath: self::optString($data, 'previousBaseManifestPath'),
            previousTreeDir: self::reqString($data, 'previousTreeDir'),
            targetReleaseId: self::reqString($data, 'targetReleaseId'),
            targetManifestPath: self::reqString($data, 'targetManifestPath'),
            targetBaseManifestPath: self::optString($data, 'targetBaseManifestPath'),
            targetTreeDir: self::reqString($data, 'targetTreeDir'),
            schemaPlanDigest: self::reqString($data, 'schemaPlanDigest'),
            targetSchemaVersion: self::reqInt($data, 'targetSchemaVersion'),
            currentLink: self::reqString($data, 'currentLink'),
            lockDir: self::reqString($data, 'lockDir'),
            journalDir: self::reqString($data, 'journalDir'),
            barrierFile: self::reqString($data, 'barrierFile'),
            fallbackDir: self::reqString($data, 'fallbackDir'),
            trustRoots: $trustRoots,
            platform: self::optPlatform($data),
            now: self::optNow($data),
            requiredCompatibilityChecks: $requiredChecks,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{php: string, laravel: int, postgresql: int, os: string, architecture: string}
     */
    private static function optPlatform(array $data): array
    {
        $raw = $data['platform'] ?? null;
        if ($raw === null) {
            return [
                'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
                'laravel' => 13,
                'postgresql' => 17,
                'os' => strtolower(PHP_OS_FAMILY),
                'architecture' => php_uname('m'),
            ];
        }

        if (! is_array($raw)) {
            throw new InvalidArgumentException('Field "platform" must be a JSON object.');
        }

        return [
            'php' => self::reqString($raw, 'php'),
            'laravel' => self::reqInt($raw, 'laravel'),
            'postgresql' => self::reqInt($raw, 'postgresql'),
            'os' => self::reqString($raw, 'os'),
            'architecture' => self::reqString($raw, 'architecture'),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function optNow(array $data): DateTimeImmutable
    {
        $raw = $data['now'] ?? null;
        if ($raw === null) {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException('Field "now" must be an RFC 3339 timestamp string.');
        }

        return CanonicalJson::parseRfc3339Utc($raw, 'now');
    }

    /** @param array<string, mixed> $data */
    private static function reqString(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Missing or invalid string field \"{$field}\".");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function optString(array $data, string $field): ?string
    {
        if (! array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }
        $value = $data[$field];
        if (! is_string($value)) {
            throw new InvalidArgumentException("Field \"{$field}\" must be a string or null.");
        }

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $data */
    private static function reqInt(array $data, string $field): int
    {
        $value = $data[$field] ?? null;
        if (! is_int($value)) {
            throw new InvalidArgumentException("Missing or invalid integer field \"{$field}\".");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function reqBool(array $data, string $field): bool
    {
        $value = $data[$field] ?? null;
        if (! is_bool($value)) {
            throw new InvalidArgumentException("Missing or invalid boolean field \"{$field}\".");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function optBool(array $data, string $field, bool $default): bool
    {
        if (! array_key_exists($field, $data) || $data[$field] === null) {
            return $default;
        }
        $value = $data[$field];
        if (! is_bool($value)) {
            throw new InvalidArgumentException("Field \"{$field}\" must be a boolean.");
        }

        return $value;
    }
}
