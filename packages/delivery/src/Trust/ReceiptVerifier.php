<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\VerifiedPayload;
use FlexCMS\Delivery\Trust\Data\VerifiedReceipt;

final readonly class ReceiptVerifier
{
    private const array REQUIRED_FIELDS = [
        'format',
        'issuer',
        'kid',
        'sequence',
        'receiptId',
        'installationId',
        'licenseRef',
        'product',
        'profile',
        'domain',
        'issuedAt',
        'runGrant',
        'updatesUntil',
        'grantedReleases',
        'addons',
        'mode',
    ];

    private const array ALLOWED_MODES = ['active', 'sales_restricted', 'read_only'];

    private const array ALLOWED_RUN_GRANTS = ['perpetual', 'subscription'];

    private const array ALLOWED_PROFILES = ['cms', 'store'];

    public function verify(VerifiedPayload $payload, InstallationIdentity $identity): VerifiedReceipt
    {
        if ($payload->format !== 'entitlement.v1' || $payload->role !== 'entitlement') {
            throw new TrustException('format_mismatch', 'verify_receipt', 'Expected entitlement.v1 payload.', 400);
        }

        $data = $payload->data;
        foreach (array_keys($data) as $field) {
            if (! in_array($field, self::REQUIRED_FIELDS, true)) {
                throw new TrustException('unknown_field', 'verify_receipt', "Unexpected receipt field: {$field}.", 400, ['field' => (string) $field]);
            }
        }
        foreach (self::REQUIRED_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                throw new TrustException('missing_field', 'verify_receipt', "Missing required receipt field: {$field}.", 400, ['field' => $field]);
            }
        }

        foreach (['receiptId', 'installationId', 'licenseRef', 'product', 'profile', 'domain', 'issuedAt', 'runGrant', 'updatesUntil', 'mode'] as $strField) {
            if (! is_string($data[$strField]) || $data[$strField] === '') {
                throw new TrustException('invalid_field_type', 'verify_receipt', "Field {$strField} must be a non-empty string.", 400, ['field' => $strField]);
            }
        }
        if (! is_int($data['sequence']) || $data['sequence'] < 1) {
            throw new TrustException('invalid_sequence', 'verify_receipt', 'Receipt sequence must be a positive integer.', 400);
        }
        if (! in_array($data['profile'], self::ALLOWED_PROFILES, true)) {
            throw new TrustException('invalid_profile', 'verify_receipt', "Unsupported receipt profile '{$data['profile']}'.", 400);
        }
        if (! in_array($data['mode'], self::ALLOWED_MODES, true)) {
            throw new TrustException('invalid_mode', 'verify_receipt', "Unsupported receipt mode '{$data['mode']}'.", 400);
        }
        if (! in_array($data['runGrant'], self::ALLOWED_RUN_GRANTS, true)) {
            throw new TrustException('invalid_run_grant', 'verify_receipt', "Unsupported runGrant '{$data['runGrant']}'.", 400);
        }

        $issuedAt = CanonicalJson::parseRfc3339Utc($data['issuedAt'], 'issuedAt');
        $updatesUntil = CanonicalJson::parseRfc3339Utc($data['updatesUntil'], 'updatesUntil');

        $types = $payload->jsonTypes;
        if (! CanonicalJson::isJsonList($data['grantedReleases'], $types, '/grantedReleases')) {
            throw new TrustException('invalid_granted_releases', 'verify_receipt', 'grantedReleases must be a JSON array of strings.', 400);
        }
        $grantedReleases = [];
        foreach ($data['grantedReleases'] as $release) {
            if (! is_string($release) || $release === '') {
                throw new TrustException('invalid_granted_releases', 'verify_receipt', 'Each granted release must be a non-empty string.', 400);
            }
            $grantedReleases[] = $release;
        }

        if (! CanonicalJson::isJsonList($data['addons'], $types, '/addons')) {
            throw new TrustException('invalid_addons', 'verify_receipt', 'addons must be a JSON array.', 400);
        }
        $addons = [];
        foreach ($data['addons'] as $idx => $addon) {
            $addons[] = $this->validateAddon($addon, $types, '/addons/'.$idx);
        }

        // Bindings against target installation identity
        if ($identity->expectedIssuer !== null && $payload->issuer !== $identity->expectedIssuer) {
            throw new TrustException('issuer_mismatch', 'verify_receipt', 'Receipt issuer does not match expected issuer.', 403);
        }
        if ($data['installationId'] !== $identity->installationId) {
            throw new TrustException(
                'installation_mismatch',
                'verify_receipt',
                'Receipt installationId does not match this installation.',
                403,
                ['expected' => $identity->installationId, 'actual' => $data['installationId']],
            );
        }
        if ($data['product'] !== $identity->product) {
            throw new TrustException(
                'product_mismatch',
                'verify_receipt',
                'Receipt product does not match this installation.',
                403,
                ['expected' => $identity->product, 'actual' => $data['product']],
            );
        }
        if ($data['profile'] !== $identity->profile) {
            throw new TrustException(
                'profile_mismatch',
                'verify_receipt',
                'Receipt profile does not match this installation.',
                403,
                ['expected' => $identity->profile, 'actual' => $data['profile']],
            );
        }
        if (strtolower($data['domain']) !== strtolower($identity->domain)) {
            throw new TrustException(
                'domain_mismatch',
                'verify_receipt',
                'Receipt domain does not match this installation.',
                403,
                ['expected' => $identity->domain, 'actual' => $data['domain']],
            );
        }

        return new VerifiedReceipt(
            format: $payload->format,
            issuer: $payload->issuer,
            kid: $payload->kid,
            sequence: $data['sequence'],
            receiptId: $data['receiptId'],
            installationId: $data['installationId'],
            licenseRef: $data['licenseRef'],
            product: $data['product'],
            profile: $data['profile'],
            domain: $data['domain'],
            issuedAt: $issuedAt,
            runGrant: $data['runGrant'],
            updatesUntil: $updatesUntil,
            grantedReleases: $grantedReleases,
            addons: $addons,
            mode: $data['mode'],
            envelopeDigest: $payload->envelopeDigest,
            rawEnvelopeBytes: $payload->rawEnvelopeBytes,
        );
    }

    /**
     * @param  array<string, 'object'|'array'>  $types
     * @return array{grantId: string, packageId: string, versions: list<string>, site: string, reenable: bool}
     */
    private function validateAddon(mixed $addon, array $types, string $path): array
    {
        if (! CanonicalJson::isJsonObject($addon, $types, $path)) {
            throw new TrustException('invalid_addons', 'verify_receipt', 'Each addon grant must be a JSON object.', 400);
        }
        $allowed = ['grantId', 'packageId', 'versions', 'site', 'reenable'];
        foreach (array_keys($addon) as $field) {
            if (! in_array($field, $allowed, true)) {
                throw new TrustException('unknown_field', 'verify_receipt', "Unexpected addon field: {$field}.", 400);
            }
        }
        foreach ($allowed as $field) {
            if (! array_key_exists($field, $addon)) {
                throw new TrustException('missing_field', 'verify_receipt', "Missing addon field: {$field}.", 400);
            }
        }
        if (! is_string($addon['grantId']) || $addon['grantId'] === ''
            || ! is_string($addon['packageId']) || $addon['packageId'] === ''
            || ! is_string($addon['site']) || $addon['site'] === ''
            || ! is_bool($addon['reenable'])
            || ! CanonicalJson::isJsonList($addon['versions'], $types, $path.'/versions')) {
            throw new TrustException('invalid_addons', 'verify_receipt', 'Invalid addon grant field types.', 400);
        }
        $versions = [];
        foreach ($addon['versions'] as $ver) {
            if (! is_string($ver) || $ver === '') {
                throw new TrustException('invalid_addons', 'verify_receipt', 'Invalid addon version string.', 400);
            }
            $versions[] = $ver;
        }

        return [
            'grantId' => $addon['grantId'],
            'packageId' => $addon['packageId'],
            'versions' => $versions,
            'site' => $addon['site'],
            'reenable' => $addon['reenable'],
        ];
    }
}
