<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;
use PDOException;
use Throwable;

final readonly class ActivationEndpoint
{
    private const array FORBIDDEN_CLIENT_FIELDS = [
        'appDb',
        'controlDb',
        'dbPassword',
        'adminPassword',
        'adminEmail',
        'cart',
        'customer',
        'order',
    ];

    public function __construct(
        private PublisherStore $store,
        private PublisherKeyring $keyring,
        private ?DateTimeImmutable $fixedNow = null,
    ) {}

    /**
     * Handles POST /v1/activations.
     * STRICT order: auth key -> domain binding -> payload validation -> atomic PG transaction.
     *
     * @param  array<string, string>  $headers  Lowercased HTTP headers
     * @return array{status: int, body: array<string, mixed>, dropAfterCommit?: bool}
     */
    public function post(array $headers, string $rawBody): array
    {
        $headerDomain = strtolower(trim($headers['x-domain'] ?? ''));

        // 1. STRICT FIRST CHECK: Activation key auth BEFORE payload validation
        $license = $this->authenticateKey($headers, 'activation.post', null, null, $headerDomain);
        if (isset($license['errorResponse'])) {
            return $license['errorResponse'];
        }

        // 2. STRICT SECOND CHECK: Mandatory X-Domain binding BEFORE payload validation
        $domainError = $this->verifyRequiredDomain($headerDomain, $license, 'activation.post', null, null);
        if ($domainError !== null) {
            return $domainError;
        }

        // 3. Parse and validate JSON payload
        try {
            $data = CanonicalJson::decodeStrict($rawBody);
        } catch (TrustException $e) {
            $this->store->recordAuditEvent('activation.denied', 422, $e->errorCode, null, null, $license['allowed_domain'], []);

            return $this->error(422, $e->errorCode, 'Invalid activation JSON payload.');
        }
        if (! is_array($data) || array_is_list($data)) {
            $this->store->recordAuditEvent('activation.denied', 422, 'invalid_payload', null, null, $license['allowed_domain'], []);

            return $this->error(422, 'invalid_payload', 'Activation payload must be a JSON object.');
        }

        // Reject forbidden client/DB/admin/cart data on publisher boundary
        foreach (self::FORBIDDEN_CLIENT_FIELDS as $forbidden) {
            if (array_key_exists($forbidden, $data)) {
                $this->store->recordAuditEvent('activation.denied', 400, 'forbidden_client_data', null, null, $license['allowed_domain'], [
                    'field' => $forbidden,
                ]);

                return $this->error(400, 'forbidden_client_data', "Client secret or domain field '{$forbidden}' must never be transmitted to publisher.");
            }
        }

        // Verify domain/profile/product authorization BEFORE remaining field checks
        $domain = strtolower(trim((string) ($data['domain'] ?? '')));
        $profile = strtolower(trim((string) ($data['profile'] ?? '')));
        $product = trim((string) ($data['product'] ?? ''));
        $activationId = trim((string) ($data['activationId'] ?? ''));
        $installationId = trim((string) ($data['installationId'] ?? ''));

        if ($domain !== '' && $domain !== $license['allowed_domain']) {
            $this->store->recordAuditEvent('activation.denied', 403, 'domain_not_allowed', $activationId ?: null, $installationId ?: null, $license['allowed_domain'], [
                'attemptedDomain' => $domain,
            ]);

            return $this->error(403, 'domain_not_allowed', 'Activation domain is not allowed for this license.');
        }
        if ($profile !== '' && $profile !== $license['profile']) {
            $this->store->recordAuditEvent('activation.denied', 403, 'profile_not_allowed', $activationId ?: null, $installationId ?: null, $license['allowed_domain'], [
                'attemptedProfile' => $profile,
            ]);

            return $this->error(403, 'profile_not_allowed', 'Activation profile is not allowed for this license.');
        }
        if ($product !== '' && $product !== $license['product']) {
            $this->store->recordAuditEvent('activation.denied', 403, 'product_not_allowed', $activationId ?: null, $installationId ?: null, $license['allowed_domain'], [
                'attemptedProduct' => $product,
            ]);

            return $this->error(403, 'product_not_allowed', 'Activation product is not allowed for this license.');
        }

        // Now validate required fields
        $intentHash = (string) ($data['intentHash'] ?? '');
        $installPubKey = (string) ($data['installPubKey'] ?? '');
        $nonce = (string) ($data['nonce'] ?? '');
        $proofSignature = (string) ($data['proofSignature'] ?? '');
        $stage1Token = isset($data['stage1CommitToken']) && is_string($data['stage1CommitToken']) && $data['stage1CommitToken'] !== ''
            ? $data['stage1CommitToken']
            : null;

        if ($activationId === '' || $installationId === '' || $domain === '' || $profile === '' || $product === ''
            || ! CanonicalJson::isLowerHex($intentHash, 64) || $installPubKey === '' || $nonce === '' || $proofSignature === '') {
            $this->store->recordAuditEvent('activation.denied', 422, 'invalid_payload', $activationId ?: null, $installationId ?: null, $license['allowed_domain'], []);

            return $this->error(422, 'invalid_payload', 'Missing or invalid required activation fields.');
        }

        // Verify proof-of-possession signature over activate challenge
        if (! $this->verifyProof($installPubKey, "activate\0{$activationId}\0{$installationId}\0{$intentHash}\0{$nonce}", $proofSignature)) {
            $this->store->recordAuditEvent('activation.denied', 403, 'invalid_proof_signature', $activationId, $installationId, $license['allowed_domain'], []);

            return $this->error(403, 'invalid_proof_signature', 'Installation key proof-of-possession failed.');
        }

        // 4. Atomic PostgreSQL transaction: serialize by license row, enforce 1 active seat, bind & sign receipt
        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $lockedLicense = $this->store->lockLicense((string) $license['license_ref']);
            if ($lockedLicense === null) {
                $pdo->rollBack();

                return $this->error(403, 'invalid_activation_key', 'License no longer exists.');
            }
            $license = $lockedLicense;

            $existing = $this->store->findActivationById($activationId, true);
            if ($existing !== null) {
                $reconcile = $this->reconcileExisting(
                    existing: $existing,
                    licenseRef: (string) $license['license_ref'],
                    installationId: $installationId,
                    product: $product,
                    profile: $profile,
                    domain: $domain,
                    intentHash: $intentHash,
                    installPubKey: $installPubKey,
                    stage1Token: $stage1Token,
                );
                $pdo->commit();

                return $reconcile;
            }

            // Check if same installationId was already bound under another activationId
            $byInst = $this->store->findActivationByInstallationId($installationId, true);
            if ($byInst !== null) {
                $this->store->recordAuditEvent('activation.denied', 409, 'installation_already_bound', $activationId, $installationId, $license['allowed_domain'], [
                    'allowedDomain' => $license['allowed_domain'],
                    'existingActivationId' => $byInst['activation_id'],
                ]);
                $pdo->commit();

                return $this->error(409, 'installation_already_bound', 'Installation is already bound to a different activationId; authorized recovery required.');
            }

            // C8 single-seat enforcement: at most ONE active binding per license!
            $activeForLicense = $this->store->findActiveActivationByLicense((string) $license['license_ref'], true);
            if ($activeForLicense !== null) {
                $this->store->recordAuditEvent('activation.denied', 409, 'license_seat_occupied', $activationId, $installationId, $license['allowed_domain'], [
                    'allowedDomain' => $license['allowed_domain'],
                    'existingInstallationId' => $activeForLicense['installation_id'],
                ]);
                $pdo->commit();

                return $this->error(409, 'license_seat_occupied', 'License already has an active installation binding; authorized C8 transfer is required.');
            }

            $sequence = $this->store->maxSequenceForLicense((string) $license['license_ref']) + 1;
            $receiptId = "r-{$installationId}-{$sequence}";
            $now = $this->fixedNow ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $entKey = $this->keyring->keyForRole('entitlement');

            $receiptPayload = [
                'format' => 'entitlement.v1',
                'issuer' => $entKey['issuer'],
                'kid' => $entKey['kid'],
                'sequence' => $sequence,
                'receiptId' => $receiptId,
                'installationId' => $installationId,
                'licenseRef' => (string) $license['license_ref'],
                'product' => $product,
                'profile' => $profile,
                'domain' => $domain,
                'issuedAt' => $now->format('Y-m-d\TH:i:s\Z'),
                'runGrant' => (string) $license['run_grant'],
                'updatesUntil' => (string) $license['updates_until'],
                'grantedReleases' => CanonicalJson::decodeStrict((string) $license['granted_releases_json']),
                'addons' => CanonicalJson::decodeStrict((string) $license['addons_json']),
                'mode' => (string) $license['mode'],
            ];

            $receiptEnvelope = $this->keyring->signEnvelope('entitlement', $receiptPayload);

            $this->store->insertActivation([
                ':activation_id' => $activationId,
                ':installation_id' => $installationId,
                ':license_ref' => (string) $license['license_ref'],
                ':status' => 'active',
                ':product' => $product,
                ':profile' => $profile,
                ':domain' => $domain,
                ':intent_hash' => $intentHash,
                ':install_pub_key' => $installPubKey,
                ':stage1_commit_token' => $stage1Token,
                ':sequence' => $sequence,
                ':receipt_id' => $receiptId,
                ':receipt_envelope_json' => $receiptEnvelope,
            ]);

            $this->store->recordAuditEvent('activation.created', 201, null, $activationId, $installationId, $domain, [
                'receiptId' => $receiptId,
                'sequence' => $sequence,
                'profile' => $profile,
            ]);

            $pdo->commit();

            $drop = ($headers['x-test-drop-after-commit'] ?? '') === '1'
                && (getenv('TEST_ISSUER_FAULT_INJECTION') === '1' || getenv('FLEXCMS_DISPOSABLE_TEST_DB') === '1');

            return [
                'status' => 201,
                'body' => [
                    'outcome' => 'activated',
                    'activationId' => $activationId,
                    'installationId' => $installationId,
                    'receiptEnvelope' => $receiptEnvelope,
                ],
                'dropAfterCommit' => $drop,
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                // Concurrent unique violation race: reconcile stored committed result cleanly
                return $this->reconcileAfterUniqueConflict(
                    license: $license,
                    activationId: $activationId,
                    installationId: $installationId,
                    product: $product,
                    profile: $profile,
                    domain: $domain,
                    intentHash: $intentHash,
                    installPubKey: $installPubKey,
                    stage1Token: $stage1Token,
                );
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Authorizes a C8 transfer: atomically freezes the existing active binding and issues a
     * signed replacement binding with strictly higher sequence.
     *
     * @return array{frozenActivationId: string, newActivationId: string, newInstallationId: string, sequence: int, receiptEnvelope: string}
     */
    public function authorizeTransfer(
        string $licenseRef,
        string $newActivationId,
        string $newInstallationId,
        string $newDomain,
        string $newIntentHash,
        string $newInstallPubKey,
    ): array {
        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $license = $this->store->lockLicense($licenseRef);
            if ($license === null) {
                throw new \RuntimeException("License '{$licenseRef}' not found for transfer.");
            }
            $current = $this->store->findActiveActivationByLicense($licenseRef, true);
            if ($current === null) {
                throw new \RuntimeException("License '{$licenseRef}' has no active activation to transfer.");
            }

            $this->store->freezeActivation((string) $current['activation_id']);
            $nextSeq = $this->store->maxSequenceForLicense($licenseRef) + 1;
            $receiptId = "r-{$newInstallationId}-{$nextSeq}";
            $now = $this->fixedNow ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $entKey = $this->keyring->keyForRole('entitlement');
            $domain = strtolower($newDomain);

            $receiptPayload = [
                'format' => 'entitlement.v1',
                'issuer' => $entKey['issuer'],
                'kid' => $entKey['kid'],
                'sequence' => $nextSeq,
                'receiptId' => $receiptId,
                'installationId' => $newInstallationId,
                'licenseRef' => $licenseRef,
                'product' => (string) $license['product'],
                'profile' => (string) $license['profile'],
                'domain' => $domain,
                'issuedAt' => $now->format('Y-m-d\TH:i:s\Z'),
                'runGrant' => (string) $license['run_grant'],
                'updatesUntil' => (string) $license['updates_until'],
                'grantedReleases' => CanonicalJson::decodeStrict((string) $license['granted_releases_json']),
                'addons' => CanonicalJson::decodeStrict((string) $license['addons_json']),
                'mode' => (string) $license['mode'],
            ];
            $receiptEnvelope = $this->keyring->signEnvelope('entitlement', $receiptPayload);

            $this->store->insertActivation([
                ':activation_id' => $newActivationId,
                ':installation_id' => $newInstallationId,
                ':license_ref' => $licenseRef,
                ':status' => 'active',
                ':product' => (string) $license['product'],
                ':profile' => (string) $license['profile'],
                ':domain' => $domain,
                ':intent_hash' => $newIntentHash,
                ':install_pub_key' => $newInstallPubKey,
                ':stage1_commit_token' => null,
                ':sequence' => $nextSeq,
                ':receipt_id' => $receiptId,
                ':receipt_envelope_json' => $receiptEnvelope,
            ]);

            $this->store->recordAuditEvent('activation.transferred', 200, null, $newActivationId, $newInstallationId, $domain, [
                'frozenActivationId' => (string) $current['activation_id'],
                'sequence' => $nextSeq,
            ]);

            $pdo->commit();

            return [
                'frozenActivationId' => (string) $current['activation_id'],
                'newActivationId' => $newActivationId,
                'newInstallationId' => $newInstallationId,
                'sequence' => $nextSeq,
                'receiptEnvelope' => $receiptEnvelope,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Handles GET /v1/activations/{activationId}.
     * STRICT order: auth key -> domain binding -> lookup -> N03 proof & conflict checks.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public function get(string $activationId, array $headers): array
    {
        $headerDomain = strtolower(trim($headers['x-domain'] ?? ''));

        // 1. Auth key BEFORE lookup (so unauthenticated caller cannot enumerate IDs via 404)
        $license = $this->authenticateKey($headers, 'activation.get', $activationId, null, $headerDomain);
        if (isset($license['errorResponse'])) {
            return $license['errorResponse'];
        }

        $domainError = $this->verifyRequiredDomain($headerDomain, $license, 'activation.get', $activationId, null);
        if ($domainError !== null) {
            return $domainError;
        }

        $installationId = trim($headers['x-installation-id'] ?? '');
        $intentHash = trim($headers['x-intent-hash'] ?? '');
        $installPubKey = trim($headers['x-install-pubkey'] ?? '');
        $nonce = trim($headers['x-proof-nonce'] ?? '');
        $proofSig = trim($headers['x-proof-signature'] ?? '');
        $stage1Token = trim($headers['x-stage1-commit-token'] ?? '');
        $stage1TokenOrNull = $stage1Token !== '' ? $stage1Token : null;

        if ($installationId === '' || ! CanonicalJson::isLowerHex($intentHash, 64)
            || $installPubKey === '' || $nonce === '' || $proofSig === '') {
            $this->store->recordAuditEvent('activation.denied', 403, 'missing_lookup_proof', $activationId, $installationId ?: null, $license['allowed_domain'], []);

            return $this->error(403, 'missing_lookup_proof', 'Activation ID alone is insufficient; installation proof headers are required.');
        }

        if (! $this->verifyProof($installPubKey, "lookup\0{$activationId}\0{$installationId}\0{$intentHash}\0{$nonce}", $proofSig)) {
            $this->store->recordAuditEvent('activation.denied', 403, 'invalid_proof_signature', $activationId, $installationId, $license['allowed_domain'], []);

            return $this->error(403, 'invalid_proof_signature', 'Lookup proof-of-possession signature failed.');
        }

        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $existing = $this->store->findActivationById($activationId, true);
            if ($existing === null) {
                $this->store->recordAuditEvent('activation.lookup_miss', 404, 'activation_not_found', $activationId, $installationId, $license['allowed_domain'], []);
                $pdo->commit();

                return $this->error(404, 'activation_not_found', 'No activation recorded for this activationId.');
            }

            $res = $this->reconcileExisting(
                existing: $existing,
                licenseRef: (string) $license['license_ref'],
                installationId: $installationId,
                product: (string) $license['product'],
                profile: (string) $license['profile'],
                domain: $headerDomain !== '' ? $headerDomain : (string) $license['allowed_domain'],
                intentHash: $intentHash,
                installPubKey: $installPubKey,
                stage1Token: $stage1TokenOrNull,
            );
            $pdo->commit();

            return $res;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array{status: int, body: array<string, mixed>}
     */
    private function reconcileExisting(
        array $existing,
        string $licenseRef,
        string $installationId,
        string $product,
        string $profile,
        string $domain,
        string $intentHash,
        string $installPubKey,
        ?string $stage1Token,
    ): array {
        $activationId = (string) $existing['activation_id'];
        $allowedDomain = (string) $existing['domain'];

        if (($existing['status'] ?? 'active') !== 'active') {
            $this->store->recordAuditEvent('activation.denied', 409, 'activation_frozen', $activationId, $installationId, $allowedDomain, [
                'allowedDomain' => $allowedDomain,
                'status' => (string) $existing['status'],
            ]);

            return $this->error(409, 'activation_frozen', 'Activation has been frozen or superseded by an authorized transfer.');
        }

        if ($existing['license_ref'] !== $licenseRef) {
            $this->store->recordAuditEvent('activation.denied', 403, 'foreign_license_key', $activationId, $installationId, $allowedDomain, []);

            return $this->error(403, 'foreign_license_key', 'Activation belongs to a different license.');
        }

        // N03 Row 3: Clone without original local keypair -> 409 clone_key_mismatch
        if (! hash_equals((string) $existing['install_pub_key'], $installPubKey)) {
            $this->store->recordAuditEvent('activation.denied', 409, 'clone_key_mismatch', $activationId, $installationId, $allowedDomain, []);

            return $this->error(409, 'clone_key_mismatch', 'Installation public key does not match bound activation (possible clone).');
        }

        // Different domain/profile/product/installationId or N03 Row 4: Clone on new DB -> 409 clone_db_mismatch / intent_conflict
        if ($existing['installation_id'] !== $installationId
            || $existing['product'] !== $product
            || $existing['profile'] !== $profile
            || $existing['domain'] !== $domain) {
            $this->store->recordAuditEvent('activation.denied', 409, 'intent_conflict', $activationId, $installationId, $allowedDomain, [
                'attemptedDomain' => $domain,
                'attemptedProfile' => $profile,
            ]);

            return $this->error(409, 'intent_conflict', 'ActivationId already bound to a different installation/domain/profile.');
        }

        if (! hash_equals((string) $existing['intent_hash'], $intentHash)) {
            $this->store->recordAuditEvent('activation.denied', 409, 'clone_db_mismatch', $activationId, $installationId, $allowedDomain, []);

            return $this->error(409, 'clone_db_mismatch', 'Intent hash differs from bound activation (new database or altered environment).');
        }

        // N03 Row 5: Snapshot before Stage 1 / competing stage1CommitToken -> 409 clone_split_brain
        $recordedToken = is_string($existing['stage1_commit_token'] ?? null) && $existing['stage1_commit_token'] !== ''
            ? $existing['stage1_commit_token']
            : null;

        if ($recordedToken !== null && $stage1Token !== null && ! hash_equals($recordedToken, $stage1Token)) {
            $this->store->recordAuditEvent('activation.denied', 409, 'clone_split_brain', $activationId, $installationId, $allowedDomain, []);

            return $this->error(409, 'clone_split_brain', 'Competing Stage 1 commit token detected (possible split-brain snapshot).');
        }

        if ($recordedToken === null && $stage1Token !== null) {
            $this->store->updateStage1CommitToken($activationId, $stage1Token);
            $recordedToken = $stage1Token;
        }

        // N03 Row 1 & Row 2: retry_idempotent vs retry_confirmed
        $outcome = ($recordedToken !== null && $stage1Token !== null) ? 'retry_confirmed' : 'retry_idempotent';

        $this->store->recordAuditEvent('activation.replayed', 200, null, $activationId, $installationId, $allowedDomain, [
            'outcome' => $outcome,
        ]);

        return [
            'status' => 200,
            'body' => [
                'outcome' => $outcome,
                'activationId' => $activationId,
                'installationId' => $installationId,
                'receiptEnvelope' => (string) $existing['receipt_envelope_json'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $license
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function verifyRequiredDomain(
        string $headerDomain,
        array $license,
        string $operation,
        ?string $activationId,
        ?string $installationId,
    ): ?array {
        $allowedDomain = (string) $license['allowed_domain'];
        if ($headerDomain === '') {
            $this->store->recordAuditEvent('activation.denied', 403, 'missing_domain', $activationId, $installationId, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
            ]);

            return $this->error(403, 'missing_domain', 'X-Domain header is required before payload processing.');
        }
        if ($headerDomain !== $allowedDomain) {
            $this->store->recordAuditEvent('activation.denied', 403, 'domain_not_allowed', $activationId, $installationId, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
                'attemptedDomain' => $headerDomain,
            ]);

            return $this->error(403, 'domain_not_allowed', 'Requested domain is not bound to this license.');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $license
     * @return array{status: int, body: array<string, mixed>}
     */
    private function reconcileAfterUniqueConflict(
        array $license,
        string $activationId,
        string $installationId,
        string $product,
        string $profile,
        string $domain,
        string $intentHash,
        string $installPubKey,
        ?string $stage1Token,
    ): array {
        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $existing = $this->store->findActivationById($activationId, true);
            if ($existing !== null) {
                $res = $this->reconcileExisting(
                    existing: $existing,
                    licenseRef: (string) $license['license_ref'],
                    installationId: $installationId,
                    product: $product,
                    profile: $profile,
                    domain: $domain,
                    intentHash: $intentHash,
                    installPubKey: $installPubKey,
                    stage1Token: $stage1Token,
                );
                $pdo->commit();

                return $res;
            }
            $this->store->recordAuditEvent('activation.denied', 409, 'license_seat_occupied', $activationId, $installationId, (string) $license['allowed_domain'], [
                'allowedDomain' => (string) $license['allowed_domain'],
                'raceResolved' => true,
            ]);
            $pdo->commit();

            return $this->error(409, 'license_seat_occupied', 'Concurrent activation conflict: license seat is already occupied.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function authenticateKey(
        array $headers,
        string $operation,
        ?string $activationId,
        ?string $installationId,
        string $domain,
    ): array {
        $rawKey = trim($headers['x-activation-key'] ?? '');
        if ($rawKey === '') {
            $this->store->recordAuditEvent('activation.denied', 401, 'missing_activation_key', $activationId, $installationId, $domain ?: null, [
                'operation' => $operation,
            ]);

            return ['errorResponse' => $this->error(401, 'missing_activation_key', 'Missing X-Activation-Key header.')];
        }

        $license = $this->store->findLicenseByKey($rawKey);
        if ($license === null) {
            // Never log $rawKey!
            $this->store->recordAuditEvent('activation.denied', 403, 'invalid_activation_key', $activationId, $installationId, $domain ?: null, [
                'operation' => $operation,
            ]);

            return ['errorResponse' => $this->error(403, 'invalid_activation_key', 'Invalid or unknown activation key.')];
        }

        return $license;
    }

    private function verifyProof(string $pubKeyB64, string $message, string $sigB64): bool
    {
        $pub = base64_decode($pubKeyB64, true);
        $sig = base64_decode($sigB64, true);
        if ($pub === false || $sig === false
            || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($sig, $message, $pub);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function error(int $status, string $code, string $message): array
    {
        return [
            'status' => $status,
            'body' => [
                'errorCode' => $code,
                'message' => $message,
            ],
        ];
    }
}
