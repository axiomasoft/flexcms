<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use FlexCMS\Delivery\Trust\CanonicalJson;
use PDO;
use RuntimeException;

final class PublisherStore
{
    public const string DISPOSABLE_ENV_MARKER = 'FLEXCMS_DISPOSABLE_TEST_DB';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $databaseName,
    ) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public static function connectPgsql(string $host, int $port, string $database, string $username, string $password): self
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database);
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        return new self($pdo, $database);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function backendPid(): int
    {
        return (int) $this->pdo->query('SELECT pg_backend_pid()')->fetchColumn();
    }

    /**
     * Guards destructive test-DB operations behind explicit disposable environment marker & DB prefix.
     */
    public function assertDisposableEnvironment(): void
    {
        $marker = getenv(self::DISPOSABLE_ENV_MARKER);
        if ($marker !== '1' && $marker !== 'true') {
            throw new RuntimeException('disposable_db_marker_missing: refusing destructive test issuer reset without FLEXCMS_DISPOSABLE_TEST_DB=1');
        }
        if (! str_starts_with($this->databaseName, 't05_')) {
            throw new RuntimeException("disposable_db_name_forbidden: refusing destructive reset on non-disposable database '{$this->databaseName}'");
        }
    }

    public function resetSchema(): void
    {
        $this->assertDisposableEnvironment();

        $this->pdo->exec('DROP TABLE IF EXISTS pub_audit_events, pub_deliveries, pub_activations, pub_releases, pub_licenses CASCADE');
        $this->ensureSchema();
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pub_licenses (
                license_ref VARCHAR(128) PRIMARY KEY,
                key_hash CHAR(64) NOT NULL UNIQUE,
                product VARCHAR(64) NOT NULL,
                profile VARCHAR(16) NOT NULL,
                allowed_domain VARCHAR(255) NOT NULL,
                granted_releases_json TEXT NOT NULL,
                addons_json TEXT NOT NULL,
                mode VARCHAR(32) NOT NULL DEFAULT 'active',
                run_grant VARCHAR(32) NOT NULL DEFAULT 'perpetual',
                updates_until VARCHAR(32) NOT NULL
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pub_activations (
                activation_id VARCHAR(128) PRIMARY KEY,
                installation_id VARCHAR(128) NOT NULL UNIQUE,
                license_ref VARCHAR(128) NOT NULL REFERENCES pub_licenses(license_ref),
                status VARCHAR(16) NOT NULL DEFAULT 'active',
                product VARCHAR(64) NOT NULL,
                profile VARCHAR(16) NOT NULL,
                domain VARCHAR(255) NOT NULL,
                intent_hash CHAR(64) NOT NULL,
                install_pub_key TEXT NOT NULL,
                stage1_commit_token VARCHAR(128) NULL,
                sequence BIGINT NOT NULL,
                receipt_id VARCHAR(128) NOT NULL,
                receipt_envelope_json TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS pub_activations_one_active_per_license
                ON pub_activations (license_ref)
                WHERE status = 'active'
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pub_releases (
                release_id VARCHAR(128) PRIMARY KEY,
                product VARCHAR(64) NOT NULL,
                profile VARCHAR(16) NOT NULL,
                base_release_id VARCHAR(128) NULL,
                artifact_digest CHAR(64) NOT NULL,
                artifact_path TEXT NOT NULL,
                manifest_envelope_json TEXT NOT NULL,
                base_manifest_envelope_json TEXT NULL,
                file_inventory_json TEXT NULL
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pub_deliveries (
                grant_id VARCHAR(128) PRIMARY KEY,
                installation_id VARCHAR(128) NOT NULL,
                release_id VARCHAR(128) NULL,
                package_id VARCHAR(128) NULL,
                digest CHAR(64) NOT NULL,
                delivery_ref VARCHAR(128) NOT NULL UNIQUE,
                valid_until VARCHAR(32) NOT NULL,
                delivery_envelope_json TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pub_audit_events (
                id BIGSERIAL PRIMARY KEY,
                event_type VARCHAR(64) NOT NULL,
                http_status INT NOT NULL,
                error_code VARCHAR(64) NULL,
                activation_id VARCHAR(128) NULL,
                installation_id VARCHAR(128) NULL,
                domain VARCHAR(255) NULL,
                context_json TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL);
    }

    /**
     * @param  list<string>  $grantedReleases
     * @param  list<array<string, mixed>>  $addons
     */
    public function seedLicense(
        string $licenseRef,
        string $rawActivationKey,
        string $product,
        string $profile,
        string $allowedDomain,
        array $grantedReleases,
        array $addons = [],
        string $mode = 'active',
        string $runGrant = 'perpetual',
        string $updatesUntil = '2027-12-31T23:59:59Z',
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO pub_licenses (
                license_ref, key_hash, product, profile, allowed_domain,
                granted_releases_json, addons_json, mode, run_grant, updates_until
            ) VALUES (:ref, :kh, :prod, :prof, :dom, :rel, :add, :mode, :rg, :upd)
            ON CONFLICT (license_ref) DO UPDATE SET
                key_hash = EXCLUDED.key_hash,
                product = EXCLUDED.product,
                profile = EXCLUDED.profile,
                allowed_domain = EXCLUDED.allowed_domain,
                granted_releases_json = EXCLUDED.granted_releases_json,
                addons_json = EXCLUDED.addons_json,
                mode = EXCLUDED.mode,
                run_grant = EXCLUDED.run_grant,
                updates_until = EXCLUDED.updates_until
            SQL);
        $stmt->execute([
            ':ref' => $licenseRef,
            ':kh' => self::hashActivationKey($rawActivationKey),
            ':prod' => $product,
            ':prof' => $profile,
            ':dom' => strtolower($allowedDomain),
            ':rel' => CanonicalJson::encode($grantedReleases),
            ':add' => CanonicalJson::encode($addons),
            ':mode' => $mode,
            ':rg' => $runGrant,
            ':upd' => $updatesUntil,
        ]);
    }

    /**
     * @param  array<string, string>|null  $fileInventory
     */
    public function seedRelease(
        string $releaseId,
        string $product,
        string $profile,
        ?string $baseReleaseId,
        string $artifactDigest,
        string $artifactPath,
        string $manifestEnvelopeJson,
        ?string $baseManifestEnvelopeJson = null,
        ?array $fileInventory = null,
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO pub_releases (
                release_id, product, profile, base_release_id, artifact_digest,
                artifact_path, manifest_envelope_json, base_manifest_envelope_json, file_inventory_json
            ) VALUES (:id, :prod, :prof, :base, :dig, :path, :man, :bman, :inv)
            ON CONFLICT (release_id) DO UPDATE SET
                product = EXCLUDED.product,
                profile = EXCLUDED.profile,
                base_release_id = EXCLUDED.base_release_id,
                artifact_digest = EXCLUDED.artifact_digest,
                artifact_path = EXCLUDED.artifact_path,
                manifest_envelope_json = EXCLUDED.manifest_envelope_json,
                base_manifest_envelope_json = EXCLUDED.base_manifest_envelope_json,
                file_inventory_json = EXCLUDED.file_inventory_json
            SQL);
        $stmt->execute([
            ':id' => $releaseId,
            ':prod' => $product,
            ':prof' => $profile,
            ':base' => $baseReleaseId,
            ':dig' => $artifactDigest,
            ':path' => $artifactPath,
            ':man' => $manifestEnvelopeJson,
            ':bman' => $baseManifestEnvelopeJson,
            ':inv' => $fileInventory !== null ? CanonicalJson::encode($fileInventory) : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findLicenseByKey(string $rawActivationKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pub_licenses WHERE key_hash = :kh');
        $stmt->execute([':kh' => self::hashActivationKey($rawActivationKey)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lockLicense(string $licenseRef): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pub_licenses WHERE license_ref = :ref FOR UPDATE');
        $stmt->execute([':ref' => $licenseRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveActivationByLicense(string $licenseRef, bool $forUpdate = false): ?array
    {
        $sql = "SELECT * FROM pub_activations WHERE license_ref = :ref AND status = 'active'".($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':ref' => $licenseRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function maxSequenceForLicense(string $licenseRef): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sequence), 0) FROM pub_activations WHERE license_ref = :ref');
        $stmt->execute([':ref' => $licenseRef]);

        return (int) $stmt->fetchColumn();
    }

    public function freezeActivation(string $activationId): void
    {
        $stmt = $this->pdo->prepare("UPDATE pub_activations SET status = 'frozen' WHERE activation_id = :id AND status = 'active'");
        $stmt->execute([':id' => $activationId]);
    }

    public function countActiveActivations(?string $licenseRef = null): int
    {
        if ($licenseRef === null) {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM pub_activations WHERE status = 'active'")->fetchColumn();
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM pub_activations WHERE license_ref = :ref AND status = 'active'");
        $stmt->execute([':ref' => $licenseRef]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActivationById(string $activationId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM pub_activations WHERE activation_id = :id'.($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $activationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActivationByInstallationId(string $installationId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM pub_activations WHERE installation_id = :id'.($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $installationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertActivation(array $row): void
    {
        $row[':status'] = $row[':status'] ?? 'active';
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO pub_activations (
                activation_id, installation_id, license_ref, status, product, profile, domain,
                intent_hash, install_pub_key, stage1_commit_token, sequence, receipt_id, receipt_envelope_json
            ) VALUES (
                :activation_id, :installation_id, :license_ref, :status, :product, :profile, :domain,
                :intent_hash, :install_pub_key, :stage1_commit_token, :sequence, :receipt_id, :receipt_envelope_json
            )
            SQL);
        $stmt->execute($row);
    }

    public function updateStage1CommitToken(string $activationId, string $token): void
    {
        $stmt = $this->pdo->prepare('UPDATE pub_activations SET stage1_commit_token = :tok WHERE activation_id = :id AND stage1_commit_token IS NULL');
        $stmt->execute([':tok' => $token, ':id' => $activationId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRelease(string $releaseId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pub_releases WHERE release_id = :id');
        $stmt->execute([':id' => $releaseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertDelivery(array $row): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO pub_deliveries (
                grant_id, installation_id, release_id, package_id, digest,
                delivery_ref, valid_until, delivery_envelope_json
            ) VALUES (
                :grant_id, :installation_id, :release_id, :package_id, :digest,
                :delivery_ref, :valid_until, :delivery_envelope_json
            )
            SQL);
        $stmt->execute($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findDeliveryByRef(string $deliveryRef): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pub_deliveries WHERE delivery_ref = :ref');
        $stmt->execute([':ref' => $deliveryRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param  array<string, scalar|null>  $context
     */
    public function recordAuditEvent(
        string $eventType,
        int $httpStatus,
        ?string $errorCode,
        ?string $activationId,
        ?string $installationId,
        ?string $domain,
        array $context = [],
    ): void {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO pub_audit_events (
                event_type, http_status, error_code, activation_id, installation_id, domain, context_json
            ) VALUES (:et, :st, :ec, :aid, :iid, :dom, :ctx)
            SQL);
        $stmt->execute([
            ':et' => $eventType,
            ':st' => $httpStatus,
            ':ec' => $errorCode,
            ':aid' => $activationId,
            ':iid' => $installationId,
            ':dom' => $domain,
            ':ctx' => CanonicalJson::encode($context),
        ]);
    }

    public function countActivations(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM pub_activations')->fetchColumn();
    }

    public function countDeliveries(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM pub_deliveries')->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allAuditEvents(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM pub_audit_events ORDER BY id ASC');

        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public static function hashActivationKey(string $rawKey): string
    {
        return hash('sha256', "flexcms-publisher-key\x00".$rawKey);
    }
}
