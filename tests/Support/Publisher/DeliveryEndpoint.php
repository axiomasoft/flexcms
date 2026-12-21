<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class DeliveryEndpoint
{
    public function __construct(
        private PublisherStore $store,
        private PublisherKeyring $keyring,
        private int $defaultTtlSeconds = 600,
        private ?DateTimeImmutable $fixedNow = null,
    ) {}

    /**
     * Handles GET /v1/releases/{releaseId}.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public function getRelease(string $releaseId, array $headers): array
    {
        $auth = $this->authenticateBoundInstallation($headers, 'catalog.get_release');
        if (isset($auth['errorResponse'])) {
            return $auth['errorResponse'];
        }

        $release = $this->store->findRelease($releaseId);
        if ($release === null) {
            $this->store->recordAuditEvent('catalog.denied', 404, 'release_not_found', null, $auth['installationId'], $auth['domain'], [
                'releaseId' => $releaseId,
            ]);

            return $this->error(404, 'release_not_found', "Release '{$releaseId}' not found.");
        }

        $inventory = $release['file_inventory_json'] !== null
            ? CanonicalJson::decodeStrict((string) $release['file_inventory_json'])
            : null;

        return [
            'status' => 200,
            'body' => [
                'releaseId' => $releaseId,
                'manifestEnvelope' => (string) $release['manifest_envelope_json'],
                'baseManifestEnvelope' => $release['base_manifest_envelope_json'],
                'fileInventory' => $inventory,
            ],
        ];
    }

    /**
     * Handles POST /v1/deliveries.
     * STRICT order: auth key -> bound installation & domain -> payload validation -> grant check -> transactional insert.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public function issue(array $headers, string $rawBody): array
    {
        $auth = $this->authenticateBoundInstallation($headers, 'catalog.issue_delivery');
        if (isset($auth['errorResponse'])) {
            return $auth['errorResponse'];
        }

        try {
            $data = CanonicalJson::decodeStrict($rawBody);
        } catch (TrustException $e) {
            $this->store->recordAuditEvent('catalog.denied', 422, $e->errorCode, null, $auth['installationId'], $auth['domain'], []);

            return $this->error(422, $e->errorCode, 'Invalid delivery request JSON.');
        }

        if (! is_array($data) || array_is_list($data)) {
            $this->store->recordAuditEvent('catalog.denied', 422, 'invalid_payload', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.issue_delivery',
                'allowedDomain' => $auth['domain'],
            ]);

            return $this->error(422, 'invalid_payload', 'Delivery request must be a JSON object.');
        }

        $reqInstallationId = trim((string) ($data['installationId'] ?? ''));
        if ($reqInstallationId !== $auth['installationId']) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'installation_mismatch', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.issue_delivery',
                'allowedDomain' => $auth['domain'],
            ]);

            return $this->error(403, 'installation_mismatch', 'Delivery installationId does not match authenticated installation.');
        }

        $releaseId = isset($data['releaseId']) && is_string($data['releaseId']) && $data['releaseId'] !== '' ? $data['releaseId'] : null;
        if ($releaseId === null) {
            $this->store->recordAuditEvent('catalog.denied', 422, 'missing_release_id', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.issue_delivery',
                'allowedDomain' => $auth['domain'],
            ]);

            return $this->error(422, 'missing_release_id', 'releaseId is required.');
        }

        $release = $this->store->findRelease($releaseId);
        if ($release === null) {
            $this->store->recordAuditEvent('catalog.denied', 404, 'release_not_found', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.issue_delivery',
                'allowedDomain' => $auth['domain'],
                'releaseId' => $releaseId,
            ]);

            return $this->error(404, 'release_not_found', "Release '{$releaseId}' not found.");
        }

        $granted = CanonicalJson::decodeStrict((string) $auth['license']['granted_releases_json']);
        $requiredGrant = is_string($release['base_release_id'] ?? null) && $release['base_release_id'] !== ''
            ? $release['base_release_id']
            : $releaseId;
        if (! is_array($granted) || ! in_array($requiredGrant, $granted, true)) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'no_grant', null, $auth['installationId'], $auth['domain'], [
                'releaseId' => $releaseId,
            ]);

            return $this->error(403, 'no_grant', "Installation does not hold a grant for '{$releaseId}'.");
        }

        $ttl = isset($headers['x-test-delivery-ttl']) && is_numeric($headers['x-test-delivery-ttl'])
            ? (int) $headers['x-test-delivery-ttl']
            : $this->defaultTtlSeconds;

        $now = $this->fixedNow ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $validUntil = $now->modify(($ttl >= 0 ? '+' : '').$ttl.' seconds')->format('Y-m-d\TH:i:s\Z');

        $grantId = 'dlv-grant-'.bin2hex(random_bytes(8));
        $deliveryRef = 'ref-'.$releaseId.'-'.bin2hex(random_bytes(6));
        $dlvKey = $this->keyring->keyForRole('delivery');

        $deliveryPayload = [
            'format' => 'delivery.v1',
            'issuer' => $dlvKey['issuer'],
            'kid' => $dlvKey['kid'],
            'grantId' => $grantId,
            'installationId' => $auth['installationId'],
            'releaseId' => $releaseId,
            'digest' => (string) $release['artifact_digest'],
            'validUntil' => $validUntil,
            'deliveryRef' => $deliveryRef,
        ];
        $deliveryEnvelope = $this->keyring->signEnvelope('delivery', $deliveryPayload);

        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $this->store->insertDelivery([
                ':grant_id' => $grantId,
                ':installation_id' => $auth['installationId'],
                ':release_id' => $releaseId,
                ':package_id' => null,
                ':digest' => (string) $release['artifact_digest'],
                ':delivery_ref' => $deliveryRef,
                ':valid_until' => $validUntil,
                ':delivery_envelope_json' => $deliveryEnvelope,
            ]);
            $this->store->recordAuditEvent('catalog.delivery_issued', 201, null, null, $auth['installationId'], $auth['domain'], [
                'grantId' => $grantId,
                'releaseId' => $releaseId,
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'status' => 201,
            'body' => [
                'grantId' => $grantId,
                'deliveryRef' => $deliveryRef,
                'deliveryEnvelope' => $deliveryEnvelope,
            ],
        ];
    }

    /**
     * Handles GET /v1/artifacts/{deliveryRef}.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, rawBody?: string, body?: array<string, mixed>, contentType?: string}
     */
    public function downloadArtifact(string $deliveryRef, array $headers): array
    {
        $auth = $this->authenticateBoundInstallation($headers, 'catalog.download');
        if (isset($auth['errorResponse'])) {
            return $auth['errorResponse'];
        }

        $grantId = trim($headers['x-delivery-grant-id'] ?? '');
        $delivery = $this->store->findDeliveryByRef($deliveryRef);
        if ($delivery === null) {
            $this->store->recordAuditEvent('catalog.denied', 404, 'delivery_not_found', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.download',
                'allowedDomain' => $auth['domain'],
                'deliveryRef' => $deliveryRef,
            ]);

            return $this->error(404, 'delivery_not_found', 'Delivery reference not found.');
        }
        if ($delivery['installation_id'] !== $auth['installationId'] || $delivery['grant_id'] !== $grantId) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'delivery_grant_mismatch', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.download',
                'allowedDomain' => $auth['domain'],
            ]);

            return $this->error(403, 'delivery_grant_mismatch', 'Delivery grant does not match installation.');
        }

        $now = $this->fixedNow ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $validUntil = CanonicalJson::parseRfc3339Utc((string) $delivery['valid_until'], 'validUntil');
        if ($now >= $validUntil) {
            $this->store->recordAuditEvent('catalog.denied', 410, 'renew_delivery', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.download',
                'allowedDomain' => $auth['domain'],
                'grantId' => $grantId,
            ]);

            return $this->error(410, 'renew_delivery', 'Delivery grant has expired; request a new delivery without re-activating.');
        }

        $release = $this->store->findRelease((string) $delivery['release_id']);
        if ($release === null || ! is_file((string) $release['artifact_path'])) {
            $this->store->recordAuditEvent('catalog.denied', 404, 'artifact_missing', null, $auth['installationId'], $auth['domain'], [
                'operation' => 'catalog.download',
                'allowedDomain' => $auth['domain'],
                'releaseId' => (string) $delivery['release_id'],
            ]);

            return $this->error(404, 'artifact_missing', 'Artifact binary file not available.');
        }

        $bytes = (string) file_get_contents((string) $release['artifact_path']);

        return [
            'status' => 200,
            'rawBody' => $bytes,
            'contentType' => 'application/zip',
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function authenticateBoundInstallation(array $headers, string $operation): array
    {
        $rawKey = trim($headers['x-activation-key'] ?? '');
        $installationId = trim($headers['x-installation-id'] ?? '');
        $domain = strtolower(trim($headers['x-domain'] ?? ''));

        if ($rawKey === '') {
            $this->store->recordAuditEvent('catalog.denied', 401, 'missing_activation_key', null, $installationId ?: null, $domain ?: null, [
                'operation' => $operation,
            ]);

            return ['errorResponse' => $this->error(401, 'missing_activation_key', 'Missing X-Activation-Key header.')];
        }

        $license = $this->store->findLicenseByKey($rawKey);
        if ($license === null) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'invalid_activation_key', null, $installationId ?: null, $domain ?: null, [
                'operation' => $operation,
            ]);

            return ['errorResponse' => $this->error(403, 'invalid_activation_key', 'Invalid activation key.')];
        }

        $allowedDomain = (string) $license['allowed_domain'];
        if ($domain === '') {
            $this->store->recordAuditEvent('catalog.denied', 403, 'missing_domain', null, $installationId ?: null, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
            ]);

            return ['errorResponse' => $this->error(403, 'missing_domain', 'X-Domain header is required.')];
        }
        if ($domain !== $allowedDomain) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'domain_not_allowed', null, $installationId ?: null, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
                'attemptedDomain' => $domain,
            ]);

            return ['errorResponse' => $this->error(403, 'domain_not_allowed', 'Domain does not match license.')];
        }

        if ($installationId === '') {
            $this->store->recordAuditEvent('catalog.denied', 403, 'missing_installation_id', null, null, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
            ]);

            return ['errorResponse' => $this->error(403, 'missing_installation_id', 'X-Installation-Id header is required.')];
        }

        $activation = $this->store->findActivationByInstallationId($installationId);
        if ($activation === null || $activation['license_ref'] !== $license['license_ref']) {
            $this->store->recordAuditEvent('catalog.denied', 403, 'installation_not_activated', null, $installationId, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
            ]);

            return ['errorResponse' => $this->error(403, 'installation_not_activated', 'Installation is not activated for this license.')];
        }
        if (($activation['status'] ?? 'active') !== 'active') {
            $this->store->recordAuditEvent('catalog.denied', 403, 'installation_frozen', (string) $activation['activation_id'], $installationId, $allowedDomain, [
                'operation' => $operation,
                'allowedDomain' => $allowedDomain,
            ]);

            return ['errorResponse' => $this->error(403, 'installation_frozen', 'Installation binding is frozen; transfer replacement required.')];
        }

        return [
            'license' => $license,
            'activation' => $activation,
            'installationId' => $installationId,
            'domain' => (string) $license['allowed_domain'],
        ];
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
