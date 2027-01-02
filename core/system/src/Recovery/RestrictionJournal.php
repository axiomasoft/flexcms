<?php

declare(strict_types=1);

namespace Flex\System\Recovery;

use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Flex\Kernel\Support\AtomicFile;
use Flex\System\Recovery\Data\AuthenticatedCheckpoint;
use Flex\System\Recovery\Data\RestrictionIntent;
use Flex\System\Recovery\Data\RestrictionReceipt;
use Flex\Trust\Verify\CanonicalJson;
use RuntimeException;

/**
 * Independent external C10 restriction journal (`restriction.v1`).
 *
 * Stored strictly outside the application volume / B0 backup.
 * Authenticated via HMAC-SHA256 using an operator-owned secret key.
 * Enforces:
 * - Two-phase protocol (`intent` -> `confirmed`) with identical base attributes;
 * - Monotonic hash-chained positions (`previous` + `previousDigest = sha256(prev raw bytes)`);
 * - Fail-closed `permits()` (pending `intent` WITHOUT `confirmed` already denies access;
 *   missing/corrupted journal also denies access);
 * - Strict siteId level rules (null for installation-level owners like `delivery`, non-null for site-level owners).
 */
final readonly class RestrictionJournal
{
    /** @var list<string> */
    public const array INSTALLATION_LEVEL_OWNERS = ['delivery'];

    /** @var list<string> */
    public const array SITE_LEVEL_OWNERS = ['media', 'extensions', 'sites'];

    public function __construct(
        private string $storageDir,
        private string $hmacSecret,
    ) {
        if ($this->hmacSecret === '' || strlen($this->hmacSecret) < 16) {
            throw new RecoveryException('restriction_journal', 'invalid_journal_secret', 'RestrictionJournal requires a strong operator HMAC secret.');
        }
    }

    public function seedBase(string $installationId, string $restoreEpoch, int $position, string $digest): AuthenticatedCheckpoint
    {
        $this->assertValidEpoch($restoreEpoch);
        if ($position < 0 || ! CanonicalJson::isLowerHex($digest, 64)) {
            throw new RecoveryException('restriction_journal', 'invalid_base_checkpoint', 'Invalid base checkpoint position or digest.');
        }

        return $this->withLock($installationId, function () use ($installationId, $restoreEpoch, $position, $digest): AuthenticatedCheckpoint {
            $basePath = $this->basePath($installationId);
            if (is_file($basePath) || is_link($basePath)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'base_checkpoint_exists',
                    'Restriction journal base checkpoint already exists for this installation.',
                );
            }

            $cp = $this->makeCheckpoint($installationId, $restoreEpoch, $position, $digest);
            $this->atomicWriteJson($basePath, [
                'installationId' => $installationId,
                'restoreEpoch' => $restoreEpoch,
                'position' => $position,
                'digest' => $digest,
                'mac' => $cp->mac,
            ]);
            $this->writeCheckpoint($cp);

            return $cp;
        });
    }

    public function advanceEpoch(string $installationId, string $newRestoreEpoch, int $verifiedPosition, string $verifiedDigest): AuthenticatedCheckpoint
    {
        $this->assertValidEpoch($newRestoreEpoch);

        return $this->withLock($installationId, function () use ($installationId, $newRestoreEpoch, $verifiedPosition, $verifiedDigest): AuthenticatedCheckpoint {
            $current = $this->checkpoint($installationId);
            if ($current->position !== $verifiedPosition || ! hash_equals($current->digest, $verifiedDigest)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'checkpoint_mismatch',
                    'Cannot advance restriction journal epoch on unverified checkpoint.',
                );
            }

            foreach ($this->loadAllRecords($installationId) as $rec) {
                if ($rec->position > $verifiedPosition) {
                    throw new RecoveryException(
                        'restriction_journal',
                        'restriction_uncheckpointed_entry',
                        "Cannot advance restriction journal epoch with uncheckpointed entry at position {$rec->position}.",
                        ['position' => $rec->position, 'verifiedPosition' => $verifiedPosition],
                    );
                }
            }

            $updated = $this->makeCheckpoint($installationId, $newRestoreEpoch, $verifiedPosition, $verifiedDigest);
            $this->writeCheckpoint($updated);

            return $updated;
        });
    }

    public function begin(RestrictionIntent $intent): RecordedRestriction
    {
        $this->validateOwnerAndSite($intent->owner, $intent->siteId);
        $this->assertValidEpoch($intent->restoreEpoch);

        return $this->withLock($intent->installationId, function () use ($intent): RecordedRestriction {
            $cp = $this->checkpoint($intent->installationId);
            if (! hash_equals($cp->restoreEpoch, $intent->restoreEpoch)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'stale_restore_epoch',
                    'Restriction intent submitted for stale restore epoch.',
                );
            }

            $records = $this->loadAllRecords($intent->installationId);
            $cp = $this->reconcileUncheckpointedTail($cp, $records);
            foreach ($records as $existing) {
                if ($existing->changeId === $intent->changeId && $existing->stage === 'intent') {
                    if ($existing->siteId !== $intent->siteId
                        || $existing->owner !== $intent->owner
                        || $existing->objectRef !== $intent->objectRef
                        || $existing->action !== $intent->action) {
                        throw new RecoveryException(
                            'restriction_journal',
                            'restriction_conflict',
                            "Conflicting intent attributes for changeId '{$intent->changeId}'.",
                        );
                    }

                    return $existing;
                }
            }

            return $this->appendRecord(
                cp: $cp,
                stage: 'intent',
                restoreEpoch: $intent->restoreEpoch,
                changeId: $intent->changeId,
                siteId: $intent->siteId,
                owner: $intent->owner,
                objectRef: $intent->objectRef,
                action: $intent->action,
                recordedAt: $intent->recordedAt,
            );
        });
    }

    public function confirm(RestrictionReceipt $receipt): RecordedRestriction
    {
        $this->validateOwnerAndSite($receipt->owner, $receipt->siteId);
        $this->assertValidEpoch($receipt->restoreEpoch);
        if (! CanonicalJson::isLowerHex($receipt->postconditionDigest, 64)) {
            throw new RecoveryException('restriction_journal', 'invalid_receipt', 'Restriction receipt requires valid postconditionDigest.');
        }

        return $this->withLock($receipt->installationId, function () use ($receipt): RecordedRestriction {
            $cp = $this->checkpoint($receipt->installationId);
            if (! hash_equals($cp->restoreEpoch, $receipt->restoreEpoch)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'stale_restore_epoch',
                    'Restriction confirmation submitted for stale restore epoch.',
                );
            }

            $records = $this->loadAllRecords($receipt->installationId);
            $cp = $this->reconcileUncheckpointedTail($cp, $records);
            $intentRec = null;
            foreach ($records as $existing) {
                if ($existing->changeId === $receipt->changeId && $existing->stage === 'intent') {
                    $intentRec = $existing;
                }
                if ($existing->changeId === $receipt->changeId && $existing->stage === 'confirmed') {
                    if ($existing->siteId !== $receipt->siteId
                        || $existing->owner !== $receipt->owner
                        || $existing->objectRef !== $receipt->objectRef
                        || $existing->action !== $receipt->action) {
                        throw new RecoveryException(
                            'restriction_journal',
                            'restriction_phase_mismatch',
                            "Conflicting confirmation attributes for changeId '{$receipt->changeId}'.",
                        );
                    }

                    return $existing;
                }
            }

            if ($intentRec === null) {
                throw new RecoveryException(
                    'restriction_journal',
                    'missing_intent_for_confirm',
                    "Cannot confirm changeId '{$receipt->changeId}' without prior intent.",
                );
            }

            if ($intentRec->siteId !== $receipt->siteId
                || $intentRec->owner !== $receipt->owner
                || $intentRec->objectRef !== $receipt->objectRef
                || $intentRec->action !== $receipt->action) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_phase_mismatch',
                    "Confirmation attributes disagree with intent for changeId '{$receipt->changeId}'.",
                );
            }

            return $this->appendRecord(
                cp: $cp,
                stage: 'confirmed',
                restoreEpoch: $receipt->restoreEpoch,
                changeId: $receipt->changeId,
                siteId: $receipt->siteId,
                owner: $receipt->owner,
                objectRef: $receipt->objectRef,
                action: $receipt->action,
                recordedAt: $receipt->recordedAt,
            );
        });
    }

    public function checkpoint(string $installationId): AuthenticatedCheckpoint
    {
        $path = $this->checkpointPath($installationId);
        if (! is_file($path) || is_link($path)) {
            throw new RecoveryException('restriction_journal', 'checkpoint_missing', 'External restriction checkpoint is missing.');
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data)
            || ($data['installationId'] ?? null) !== $installationId
            || ! is_string($data['restoreEpoch'] ?? null)
            || ! is_int($data['position'] ?? null)
            || ! is_string($data['digest'] ?? null)
            || ! is_string($data['mac'] ?? null)) {
            throw new RecoveryException('restriction_journal', 'checkpoint_corrupt', 'External restriction checkpoint is unreadable.');
        }

        $expectedMac = $this->computeCheckpointMac($installationId, $data['restoreEpoch'], $data['position'], $data['digest']);
        if (! hash_equals($expectedMac, $data['mac'])) {
            throw new RecoveryException('restriction_journal', 'restriction_unauthenticated', 'External restriction checkpoint MAC verification failed.');
        }

        return new AuthenticatedCheckpoint(
            installationId: $installationId,
            restoreEpoch: $data['restoreEpoch'],
            position: $data['position'],
            digest: $data['digest'],
            mac: $data['mac'],
        );
    }

    /** @return array{AuthenticatedCheckpoint, list<RecordedRestriction>} */
    public function replayHistory(string $installationId, AuthenticatedCheckpoint $expected): array
    {
        // Take a consistent snapshot without holding the journal lock while applying database changes.
        return $this->withLock($installationId, function () use ($installationId, $expected): array {
            $base = $this->baseCheckpoint($installationId);
            $chain = $this->verifyChain($installationId, $base->position, $base->digest, $expected);
            if (! hash_equals($this->checkpoint($installationId)->mac, $expected->mac)) {
                throw new RecoveryException('restriction_journal', 'checkpoint_mismatch', 'Replay requires the current authenticated checkpoint.');
            }

            return [$base, $chain];
        });
    }

    /**
     * Verifies continuous hash-linked chain from `$fromPosition/$fromDigest` through `$expected` checkpoint.
     *
     * @return list<RecordedRestriction>
     */
    public function verifyChain(
        string $installationId,
        int $fromPosition,
        string $fromDigest,
        AuthenticatedCheckpoint $expected,
    ): array {
        $expectedMac = $this->computeCheckpointMac(
            $expected->installationId,
            $expected->restoreEpoch,
            $expected->position,
            $expected->digest,
        );
        if ($expected->installationId !== $installationId || ! hash_equals($expectedMac, $expected->mac)) {
            throw new RecoveryException('restriction_journal', 'restriction_unauthenticated', 'Expected external checkpoint is not authentic.');
        }

        if ($expected->position < $fromPosition) {
            throw new RecoveryException('restriction_journal', 'restriction_regression', 'External checkpoint position is behind restored DB position.');
        }

        $all = $this->loadAllRecords($installationId);
        $byPos = [];
        foreach ($all as $rec) {
            if ($rec->installationId !== $installationId) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_tampered',
                    'Restriction journal entry installationId does not match.',
                    ['position' => $rec->position],
                );
            }
            if ($rec->position > $expected->position) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_uncheckpointed_entry',
                    "Restriction journal contains record at position {$rec->position} ahead of checkpoint {$expected->position}.",
                    ['position' => $rec->position, 'checkpointPosition' => $expected->position],
                );
            }
            if (isset($byPos[$rec->position])) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_duplicate_position',
                    "Duplicate restriction journal entry at position {$rec->position}.",
                    ['position' => $rec->position],
                );
            }
            $byPos[$rec->position] = $rec;
        }

        $chain = [];
        $prevPos = $fromPosition;
        $prevDigest = $fromDigest;

        for ($pos = $fromPosition + 1; $pos <= $expected->position; $pos++) {
            if (! isset($byPos[$pos])) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_gap',
                    "Missing restriction journal entry at position {$pos}.",
                    ['missingPosition' => $pos],
                );
            }
            $rec = $byPos[$pos];
            $expectedRecordMac = $this->computeRecordMac($rec->rawBytes, $rec->digest);
            if (! hash_equals($expectedRecordMac, $rec->mac) || ! hash_equals(hash('sha256', $rec->rawBytes), $rec->digest)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_tampered',
                    "Restriction journal entry at position {$pos} failed authenticity check.",
                    ['position' => $pos],
                );
            }
            if ($rec->previous !== $prevPos || ! hash_equals($prevDigest, $rec->previousDigest)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_digest_mismatch',
                    "Hash chain broken at restriction position {$pos}.",
                    ['position' => $pos],
                );
            }

            $chain[] = $rec;
            $prevPos = $rec->position;
            $prevDigest = $rec->digest;
        }

        if (! hash_equals($prevDigest, $expected->digest)) {
            throw new RecoveryException(
                'restriction_journal',
                'restriction_digest_mismatch',
                'Final chain digest does not match authenticated external checkpoint.',
            );
        }

        return $chain;
    }

    /**
     * Fail-closed read check: returns false if journal, base checkpoint, or full hash-chain/MAC
     * verification from base checkpoint through current checkpoint fails OR if ANY `intent` or
     * `confirmed` restriction exists for the target `(installationId, siteId, owner, objectRef)`.
     */
    /** Validate the independent authenticated journal without creating any checkpoint. */
    public function assertAvailable(string $installationId): void
    {
        $base = $this->baseCheckpoint($installationId);
        $this->verifyChain($installationId, $base->position, $base->digest, $this->checkpoint($installationId));
    }

    public function permits(string $installationId, ?string $siteId, string $owner, string $objectRef): bool
    {
        try {
            $base = $this->baseCheckpoint($installationId);
            $cp = $this->checkpoint($installationId);
            $records = $this->verifyChain($installationId, $base->position, $base->digest, $cp);
        } catch (RecoveryException) {
            return false;
        }

        return array_all($records, fn (RecordedRestriction $rec): bool => ! ($rec->owner === $owner && $rec->objectRef === $objectRef && $rec->siteId === $siteId));
    }

    private function baseCheckpoint(string $installationId): AuthenticatedCheckpoint
    {
        $path = $this->basePath($installationId);
        if (! is_file($path) || is_link($path)) {
            throw new RecoveryException('restriction_journal', 'base_checkpoint_missing', 'External restriction base checkpoint is missing.');
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data)
            || ($data['installationId'] ?? null) !== $installationId
            || ! is_string($data['restoreEpoch'] ?? null)
            || ! is_int($data['position'] ?? null)
            || ! is_string($data['digest'] ?? null)
            || ! is_string($data['mac'] ?? null)) {
            throw new RecoveryException('restriction_journal', 'base_checkpoint_corrupt', 'External restriction base checkpoint is unreadable.');
        }

        $expectedMac = $this->computeCheckpointMac($installationId, $data['restoreEpoch'], $data['position'], $data['digest']);
        if (! hash_equals($expectedMac, $data['mac'])) {
            throw new RecoveryException('restriction_journal', 'restriction_unauthenticated', 'External restriction base checkpoint MAC verification failed.');
        }

        return new AuthenticatedCheckpoint(
            installationId: $installationId,
            restoreEpoch: $data['restoreEpoch'],
            position: $data['position'],
            digest: $data['digest'],
            mac: $data['mac'],
        );
    }

    /** @return list<RecordedRestriction> */
    public function records(string $installationId): array
    {
        return $this->loadAllRecords($installationId);
    }

    public function deleteRecordForNegativeTest(string $installationId, int $position): void
    {
        $path = $this->recordPath($installationId, $position);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Reconciles any continuous, authentic on-disk records ahead of the persisted checkpoint
     * (e.g. after a crash between writing `pos-*.json` and updating `checkpoint.json`).
     * Throws on any gap, duplicate, tampered MAC/digest, or broken hash chain.
     *
     * @param  list<RecordedRestriction>  $records
     */
    private function reconcileUncheckpointedTail(AuthenticatedCheckpoint $cp, array $records): AuthenticatedCheckpoint
    {
        /** @var array<int, RecordedRestriction> $tailByPos */
        $tailByPos = [];
        foreach ($records as $rec) {
            if ($rec->position <= $cp->position) {
                continue;
            }
            if ($rec->installationId !== $cp->installationId) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_tampered',
                    'Uncheckpointed restriction journal entry installationId does not match.',
                    ['position' => $rec->position],
                );
            }
            if (isset($tailByPos[$rec->position])) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_duplicate_position',
                    "Duplicate uncheckpointed restriction journal entry at position {$rec->position}.",
                    ['position' => $rec->position],
                );
            }
            $tailByPos[$rec->position] = $rec;
        }

        if ($tailByPos === []) {
            return $cp;
        }

        $maxPos = max(array_keys($tailByPos));
        $prevPos = $cp->position;
        $prevDigest = $cp->digest;

        for ($pos = $cp->position + 1; $pos <= $maxPos; $pos++) {
            if (! isset($tailByPos[$pos])) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_gap',
                    "Missing uncheckpointed restriction journal entry at position {$pos}.",
                    ['missingPosition' => $pos],
                );
            }
            $rec = $tailByPos[$pos];
            $expectedRecordMac = $this->computeRecordMac($rec->rawBytes, $rec->digest);
            if (! hash_equals($expectedRecordMac, $rec->mac) || ! hash_equals(hash('sha256', $rec->rawBytes), $rec->digest)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_tampered',
                    "Uncheckpointed restriction journal entry at position {$pos} failed authenticity check.",
                    ['position' => $pos],
                );
            }
            if (! hash_equals($cp->restoreEpoch, $rec->restoreEpoch)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_tampered',
                    "Uncheckpointed restriction journal entry at position {$pos} restoreEpoch does not match checkpoint.",
                    ['position' => $pos],
                );
            }
            if ($rec->previous !== $prevPos || ! hash_equals($prevDigest, $rec->previousDigest)) {
                throw new RecoveryException(
                    'restriction_journal',
                    'restriction_digest_mismatch',
                    "Uncheckpointed hash chain broken at restriction position {$pos}.",
                    ['position' => $pos],
                );
            }
            $prevPos = $rec->position;
            $prevDigest = $rec->digest;
        }

        $synced = $this->makeCheckpoint($cp->installationId, $cp->restoreEpoch, $prevPos, $prevDigest);
        $this->writeCheckpoint($synced);

        return $synced;
    }

    private function appendRecord(
        AuthenticatedCheckpoint $cp,
        string $stage,
        string $restoreEpoch,
        string $changeId,
        ?string $siteId,
        string $owner,
        string $objectRef,
        string $action,
        string $recordedAt,
    ): RecordedRestriction {
        $nextPos = $cp->position + 1;
        $recordPath = $this->recordPath($cp->installationId, $nextPos);
        if (is_file($recordPath) || is_link($recordPath)) {
            throw new RecoveryException(
                'restriction_journal',
                'restriction_position_exists',
                "Restriction journal record already exists at position {$nextPos}.",
                ['position' => $nextPos],
            );
        }

        $payload = [
            'format' => 'restriction.v1',
            'installationId' => $cp->installationId,
            'position' => $nextPos,
            'previous' => $cp->position,
            'previousDigest' => $cp->digest,
            'stage' => $stage,
            'restoreEpoch' => $restoreEpoch,
            'changeId' => $changeId,
            'siteId' => $siteId,
            'owner' => $owner,
            'objectRef' => $objectRef,
            'action' => $action,
            'recordedAt' => $recordedAt,
        ];

        $rawBytes = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $digest = hash('sha256', $rawBytes);
        $mac = $this->computeRecordMac($rawBytes, $digest);

        $this->atomicWriteJson($recordPath, [
            'rawBytes' => $rawBytes,
            'digest' => $digest,
            'mac' => $mac,
        ]);

        $newCp = $this->makeCheckpoint($cp->installationId, $restoreEpoch, $nextPos, $digest);
        $this->writeCheckpoint($newCp);

        return new RecordedRestriction(
            installationId: $cp->installationId,
            position: $nextPos,
            previous: $cp->position,
            previousDigest: $cp->digest,
            stage: $stage,
            restoreEpoch: $restoreEpoch,
            changeId: $changeId,
            siteId: $siteId,
            owner: $owner,
            objectRef: $objectRef,
            action: $action,
            recordedAt: $recordedAt,
            rawBytes: $rawBytes,
            digest: $digest,
            mac: $mac,
        );
    }

    /** @return list<RecordedRestriction> */
    private function loadAllRecords(string $installationId): array
    {
        $dir = $this->installDir($installationId);
        if (! is_dir($dir)) {
            return [];
        }
        $globbed = glob($dir.'/pos-*.json');
        $files = $globbed !== false ? $globbed : [];
        sort($files, SORT_STRING);

        $out = [];
        foreach ($files as $file) {
            $wrapper = json_decode((string) file_get_contents($file), true);
            if (! is_array($wrapper) || ! is_string($wrapper['rawBytes'] ?? null)
                || ! is_string($wrapper['digest'] ?? null) || ! is_string($wrapper['mac'] ?? null)) {
                throw new RecoveryException('restriction_journal', 'restriction_corrupt', 'Corrupt journal record file.');
            }
            $rawBytes = $wrapper['rawBytes'];
            $data = json_decode($rawBytes, true);
            if (! is_array($data) || ($data['format'] ?? null) !== 'restriction.v1') {
                throw new RecoveryException('restriction_journal', 'restriction_corrupt', 'Invalid restriction.v1 payload.');
            }
            $out[] = new RecordedRestriction(
                installationId: (string) $data['installationId'],
                position: (int) $data['position'],
                previous: (int) $data['previous'],
                previousDigest: (string) $data['previousDigest'],
                stage: (string) $data['stage'],
                restoreEpoch: (string) $data['restoreEpoch'],
                changeId: (string) $data['changeId'],
                siteId: isset($data['siteId']) && is_string($data['siteId']) ? $data['siteId'] : null,
                owner: (string) $data['owner'],
                objectRef: (string) $data['objectRef'],
                action: (string) $data['action'],
                recordedAt: (string) $data['recordedAt'],
                rawBytes: $rawBytes,
                digest: $wrapper['digest'],
                mac: $wrapper['mac'],
            );
        }

        usort($out, static fn (RecordedRestriction $a, RecordedRestriction $b): int => $a->position <=> $b->position);

        return $out;
    }

    private function makeCheckpoint(string $installationId, string $restoreEpoch, int $position, string $digest): AuthenticatedCheckpoint
    {
        return new AuthenticatedCheckpoint(
            installationId: $installationId,
            restoreEpoch: $restoreEpoch,
            position: $position,
            digest: $digest,
            mac: $this->computeCheckpointMac($installationId, $restoreEpoch, $position, $digest),
        );
    }

    private function writeCheckpoint(AuthenticatedCheckpoint $cp): void
    {
        $this->atomicWriteJson($this->checkpointPath($cp->installationId), [
            'installationId' => $cp->installationId,
            'restoreEpoch' => $cp->restoreEpoch,
            'position' => $cp->position,
            'digest' => $cp->digest,
            'mac' => $cp->mac,
        ]);
    }

    private function computeCheckpointMac(string $installationId, string $restoreEpoch, int $position, string $digest): string
    {
        return hash_hmac('sha256', "checkpoint.v1\n{$installationId}\n{$restoreEpoch}\n{$position}\n{$digest}", $this->hmacSecret);
    }

    private function computeRecordMac(string $rawBytes, string $digest): string
    {
        return hash_hmac('sha256', "record.v1\n{$digest}\n{$rawBytes}", $this->hmacSecret);
    }

    private function validateOwnerAndSite(string $owner, ?string $siteId): void
    {
        if (in_array($owner, self::INSTALLATION_LEVEL_OWNERS, true)) {
            if ($siteId !== null) {
                throw new RecoveryException('restriction_journal', 'invalid_site_level', "Installation-level owner '{$owner}' requires siteId = null.");
            }

            return;
        }
        if (in_array($owner, self::SITE_LEVEL_OWNERS, true)) {
            if ($siteId === null || trim($siteId) === '') {
                throw new RecoveryException('restriction_journal', 'missing_site_id', "Site-level owner '{$owner}' requires non-null siteId.");
            }

            return;
        }
        throw new RecoveryException('restriction_journal', 'unknown_owner', "Unknown restriction owner '{$owner}'.");
    }

    private function assertValidEpoch(string $epoch): void
    {
        if (! CanonicalJson::isLowerHex($epoch, 64)) {
            throw new RecoveryException('restriction_journal', 'invalid_restore_epoch', 'restoreEpoch must be 64 lowercase hex characters.');
        }
    }

    public function installationDirectory(string $installationId): string
    {
        return rtrim($this->storageDir, '/').'/'.hash('sha256', $installationId);
    }

    private function installDir(string $installationId): string
    {
        return $this->installationDirectory($installationId);
    }

    private function checkpointPath(string $installationId): string
    {
        return $this->installDir($installationId).'/checkpoint.json';
    }

    private function basePath(string $installationId): string
    {
        return $this->installDir($installationId).'/base.json';
    }

    private function recordPath(string $installationId, int $position): string
    {
        return $this->installDir($installationId).'/pos-'.str_pad((string) $position, 8, '0', STR_PAD_LEFT).'.json';
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function withLock(string $installationId, callable $work): mixed
    {
        $dir = $this->installDir($installationId);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $fp = fopen($dir.'/journal.lock', 'c+b');
        if ($fp === false) {
            throw new RecoveryException('restriction_journal', 'lock_failed', 'Unable to open restriction journal lock.');
        }
        try {
            if (! flock($fp, LOCK_EX)) {
                throw new RecoveryException('restriction_journal', 'lock_failed', 'Unable to acquire restriction journal lock.');
            }

            return $work();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** @param array<string, mixed> $data */
    private function atomicWriteJson(string $path, array $data): void
    {
        try {
            AtomicFile::write(
                path: $path,
                contents: CanonicalJson::encode($data)."\n",
                fileMode: 0600,
                dirMode: 0700,
            );
        } catch (RuntimeException $e) {
            throw new RecoveryException('restriction_journal', 'write_failed', 'Unable to commit restriction journal file.', [], $e);
        }
    }
}
