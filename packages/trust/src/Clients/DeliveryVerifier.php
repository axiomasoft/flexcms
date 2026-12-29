<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients;

use DateTimeImmutable;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\DeliveryRequest;
use FlexCMS\Trust\Verify\Data\VerifiedDelivery;
use FlexCMS\Trust\Verify\Data\VerifiedPayload;
use FlexCMS\Trust\Verify\TrustException;

final readonly class DeliveryVerifier
{
    private const array BASE_FIELDS = [
        'format',
        'issuer',
        'kid',
        'grantId',
        'installationId',
        'digest',
        'validUntil',
        'deliveryRef',
    ];

    private const array TARGET_FIELDS = ['releaseId', 'packageId'];

    public function verify(VerifiedPayload $payload, DeliveryRequest $request): VerifiedDelivery
    {
        if ($payload->format !== 'delivery.v1' || $payload->role !== 'delivery') {
            throw new TrustException('format_mismatch', 'verify_delivery', 'Expected delivery.v1 payload.', 400);
        }

        $data = $payload->data;
        $allowed = array_merge(self::BASE_FIELDS, self::TARGET_FIELDS);
        foreach (array_keys($data) as $field) {
            if (! in_array($field, $allowed, true)) {
                throw new TrustException('unknown_field', 'verify_delivery', "Unexpected delivery field: {$field}.", 400, ['field' => $field]);
            }
        }
        foreach (self::BASE_FIELDS as $field) {
            if (! isset($data[$field]) || ! is_string($data[$field]) || $data[$field] === '') {
                throw new TrustException('missing_field', 'verify_delivery', "Missing or invalid delivery field: {$field}.", 400, ['field' => $field]);
            }
        }

        $hasRelease = array_key_exists('releaseId', $data);
        $hasPackage = array_key_exists('packageId', $data);
        if ($hasRelease === $hasPackage) {
            throw new TrustException(
                'ambiguous_delivery_target',
                'verify_delivery',
                'Delivery grant must specify exactly one of releaseId or packageId.',
                400,
            );
        }

        $releaseId = null;
        $packageId = null;
        if ($hasRelease) {
            if (! is_string($data['releaseId']) || $data['releaseId'] === '') {
                throw new TrustException('invalid_field_type', 'verify_delivery', 'releaseId must be a non-empty string.', 400);
            }
            $releaseId = $data['releaseId'];
        } else {
            if (! is_string($data['packageId']) || $data['packageId'] === '') {
                throw new TrustException('invalid_field_type', 'verify_delivery', 'packageId must be a non-empty string.', 400);
            }
            $packageId = $data['packageId'];
        }

        if (! CanonicalJson::isLowerHex($data['digest'], 64)) {
            throw new TrustException('invalid_digest', 'verify_delivery', 'Delivery digest must be 64 lowercase hex chars.', 400);
        }

        $validUntil = CanonicalJson::parseRfc3339Utc($data['validUntil'], 'validUntil');

        if ($request->expectedIssuer !== null && $payload->issuer !== $request->expectedIssuer) {
            throw new TrustException('issuer_mismatch', 'verify_delivery', 'Delivery issuer mismatch.', 403);
        }
        if ($data['installationId'] !== $request->installationId) {
            throw new TrustException(
                'installation_mismatch',
                'verify_delivery',
                'Delivery installationId does not match request.',
                403,
                ['expected' => $request->installationId, 'actual' => $data['installationId']],
            );
        }
        if ($request->releaseId !== null && $releaseId !== $request->releaseId) {
            throw new TrustException(
                'delivery_target_mismatch',
                'verify_delivery',
                'Delivery grant releaseId does not match requested release.',
                403,
                ['expected' => $request->releaseId, 'actual' => $releaseId],
            );
        }
        if ($request->packageId !== null && $packageId !== $request->packageId) {
            throw new TrustException(
                'delivery_target_mismatch',
                'verify_delivery',
                'Delivery grant packageId does not match requested package.',
                403,
                ['expected' => $request->packageId, 'actual' => $packageId],
            );
        }
        if ($request->expectedDigest !== null && ! hash_equals($request->expectedDigest, $data['digest'])) {
            throw new TrustException(
                'delivery_digest_mismatch',
                'verify_delivery',
                'Delivery grant digest does not match expected artifact digest.',
                403,
            );
        }

        // Strict expiry: at exact validUntil timestamp, the delivery grant is ALREADY expired (renew_delivery)
        if ($request->now >= $validUntil) {
            throw new TrustException(
                'renew_delivery',
                'verify_delivery',
                "Delivery grant '{$data['grantId']}' expired at {$data['validUntil']}.",
                403,
                ['grantId' => $data['grantId']],
            );
        }

        return new VerifiedDelivery(
            format: $payload->format,
            issuer: $payload->issuer,
            kid: $payload->kid,
            grantId: $data['grantId'],
            installationId: $data['installationId'],
            releaseId: $releaseId,
            packageId: $packageId,
            digest: $data['digest'],
            validUntil: $validUntil,
            deliveryRef: $data['deliveryRef'],
            envelopeDigest: $payload->envelopeDigest,
        );
    }

    /**
     * Re-checks delivery grant expiration at any boundary (e.g. immediately after download, before extraction).
     */
    public function assertNotExpired(VerifiedDelivery $delivery, DateTimeImmutable $now): void
    {
        if ($now >= $delivery->validUntil) {
            throw new TrustException(
                'renew_delivery',
                'verify_delivery',
                "Delivery grant '{$delivery->grantId}' expired at {$delivery->validUntil->format('Y-m-d\TH:i:s\Z')}.",
                403,
                ['grantId' => $delivery->grantId],
            );
        }
    }
}
