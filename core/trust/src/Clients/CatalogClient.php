<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients;

use FlexCMS\Trust\Clients\Contracts\ClientHttpTransport;
use FlexCMS\Trust\Clients\Data\ActivationProof;
use FlexCMS\Trust\Clients\Data\DownloadResult;
use FlexCMS\Trust\Clients\Data\SignedEnvelope;
use FlexCMS\Trust\Clients\Data\TemporaryTarget;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\DeliveryRequest;
use FlexCMS\Trust\Verify\Data\VerifiedDelivery;
use FlexCMS\Trust\Verify\TrustException;

final readonly class CatalogClient
{
    public function __construct(
        private string $catalogBaseUrl,
        private ClientHttpTransport $transport,
    ) {}

    /**
     * Fetches signed release manifest (and optional signed base publisher manifest for studio builds).
     *
     * @return array{manifestEnvelope: string, baseManifestEnvelope: ?string, expectedInventory: ?array<string, string>}
     */
    public function fetchReleaseManifest(string $releaseId, ActivationProof $proof, string $domain): array
    {
        $response = $this->transport->request(
            method: 'GET',
            url: rtrim($this->catalogBaseUrl, '/').'/v1/releases/'.rawurlencode($releaseId),
            headers: [
                'Accept' => 'application/json',
                'X-Activation-Key' => $proof->activationKey,
                'X-Installation-Id' => $proof->installationId,
                'X-Domain' => $domain,
            ],
        );

        if ($response['status'] !== 200) {
            $this->throwCatalogError($response['status'], $response['body'], 'fetch_manifest');
        }

        try {
            $decoded = CanonicalJson::decodeStrict($response['body']);
        } catch (TrustException $e) {
            throw new ClientException('catalog', 'invalid_catalog_response', 'Catalog returned invalid manifest JSON.', 'retry_catalog', [], $e);
        }

        if (! is_array($decoded) || ! isset($decoded['manifestEnvelope']) || ! is_string($decoded['manifestEnvelope'])) {
            throw new ClientException('catalog', 'missing_manifest_envelope', 'Catalog response missing manifestEnvelope.', 'retry_catalog');
        }

        $inventory = null;
        if (isset($decoded['fileInventory']) && is_array($decoded['fileInventory'])) {
            $inventory = [];
            foreach ($decoded['fileInventory'] as $path => $sha) {
                $inventory[(string) $path] = (string) $sha;
            }
        }

        return [
            'manifestEnvelope' => $decoded['manifestEnvelope'],
            'baseManifestEnvelope' => isset($decoded['baseManifestEnvelope']) && is_string($decoded['baseManifestEnvelope'])
                ? $decoded['baseManifestEnvelope']
                : null,
            'expectedInventory' => $inventory,
        ];
    }

    public function grant(DeliveryRequest $request, ActivationProof $proof, string $domain): SignedEnvelope
    {
        $payload = [
            'installationId' => $request->installationId,
            'requestId' => 'dlv-'.bin2hex(random_bytes(8)),
        ];
        if ($request->releaseId !== null) {
            $payload['releaseId'] = $request->releaseId;
        }
        if ($request->packageId !== null) {
            $payload['packageId'] = $request->packageId;
        }

        $response = $this->transport->request(
            method: 'POST',
            url: rtrim($this->catalogBaseUrl, '/').'/v1/deliveries',
            headers: [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-Activation-Key' => $proof->activationKey,
                'X-Installation-Id' => $request->installationId,
                'X-Domain' => $domain,
            ],
            body: CanonicalJson::encode($payload),
        );

        if ($response['status'] !== 200 && $response['status'] !== 201) {
            $this->throwCatalogError($response['status'], $response['body'], 'delivery_grant');
        }

        try {
            $decoded = CanonicalJson::decodeStrict($response['body']);
        } catch (TrustException $e) {
            throw new ClientException('catalog', 'invalid_delivery_response', 'Catalog returned invalid delivery JSON.', 'retry_delivery', [], $e);
        }

        if (! is_array($decoded) || ! isset($decoded['deliveryEnvelope']) || ! is_string($decoded['deliveryEnvelope'])) {
            throw new ClientException('catalog', 'missing_delivery_envelope', 'Catalog response missing deliveryEnvelope.', 'retry_delivery');
        }

        return new SignedEnvelope(
            rawBytes: $decoded['deliveryEnvelope'],
            httpStatus: $response['status'],
            outcomeCode: 'delivery_granted',
        );
    }

    public function fetch(VerifiedDelivery $delivery, TemporaryTarget $target, ActivationProof $proof, string $domain): DownloadResult
    {
        $dir = dirname($target->archivePath);
        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new ClientException('download', 'staging_dir_create_failed', 'Unable to create download attempt directory.', 'check_permissions');
            }
        }
        @chmod($dir, 0700);

        $response = $this->transport->request(
            method: 'GET',
            url: rtrim($this->catalogBaseUrl, '/').'/v1/artifacts/'.rawurlencode($delivery->deliveryRef),
            headers: [
                'Accept' => 'application/octet-stream',
                'X-Activation-Key' => $proof->activationKey,
                'X-Installation-Id' => $delivery->installationId,
                'X-Delivery-Grant-Id' => $delivery->grantId,
                'X-Domain' => $domain,
            ],
            body: null,
            timeoutSeconds: $target->timeoutSeconds,
            maxBytes: $target->maxBytes,
        );

        if ($response['status'] !== 200) {
            $this->throwCatalogError($response['status'], $response['body'], 'download');
        }

        $bytes = $response['body'];
        $written = @file_put_contents($target->archivePath, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($target->archivePath);
            throw new ClientException('download', 'archive_write_failed', 'Failed to persist downloaded archive.', 'check_disk_space');
        }
        @chmod($target->archivePath, 0600);

        return new DownloadResult(
            archivePath: $target->archivePath,
            bytesWritten: $written,
            sha256: hash('sha256', $bytes),
            deliveryRef: $delivery->deliveryRef,
        );
    }

    private function throwCatalogError(int $status, string $body, string $stage): never
    {
        $errorCode = match ($status) {
            401 => 'catalog_unauthorized',
            403 => 'catalog_forbidden',
            404 => 'artifact_not_found',
            410 => 'renew_delivery',
            default => 'catalog_http_error',
        };
        $message = "Catalog rejected request with HTTP {$status}.";

        if ($body !== '') {
            try {
                $decoded = CanonicalJson::decodeStrict($body);
                if (is_array($decoded)) {
                    if (isset($decoded['errorCode']) && is_string($decoded['errorCode']) && $decoded['errorCode'] !== '') {
                        $errorCode = $decoded['errorCode'];
                    }
                    if (isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '') {
                        $message = $decoded['message'];
                    }
                }
            } catch (TrustException) {
                // Keep generic message
            }
        }

        throw new ClientException(
            stage: $stage,
            errorCode: $errorCode,
            message: $message,
            operatorAction: $errorCode === 'renew_delivery' ? 'request_fresh_delivery_without_reactivation' : 'verify_entitlement_and_retry',
            context: ['httpStatus' => $status],
        );
    }
}
