<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust;

use FlexCMS\Delivery\Trust\Data\VerifiedPayload;

final readonly class BlockDataVerifier
{
    private const array ALLOWED_FIELDS = [
        'format',
        'kid',
        'publisher',
        'packageId',
        'version',
        'hostContract',
        'allowedProfiles',
        'renderer',
        'permissions',
        'fields',
        'values',
        'fallback',
    ];

    /**
     * Validates a signed block-data.v1 declarative package payload, rejecting any
     * unknown or executable fields (such as "script" in case 8 forbidden-data).
     *
     * @return array<string, mixed>
     */
    public function verify(VerifiedPayload $payload): array
    {
        if ($payload->format !== 'block-data.v1' || $payload->role !== 'block_data') {
            throw new TrustException('format_mismatch', 'verify_block_data', 'Expected block-data.v1 payload.', 400);
        }

        $data = $payload->data;
        $types = $payload->jsonTypes;

        foreach (array_keys($data) as $field) {
            if (! in_array($field, self::ALLOWED_FIELDS, true)) {
                throw new TrustException(
                    'unknown_field',
                    'verify_block_data',
                    "Unexpected or forbidden block-data field: {$field}.",
                    400,
                    ['field' => (string) $field],
                );
            }
        }
        foreach (self::ALLOWED_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                throw new TrustException(
                    'missing_field',
                    'verify_block_data',
                    "Missing required block-data field: {$field}.",
                    400,
                    ['field' => $field],
                );
            }
        }

        foreach (['publisher', 'packageId', 'version', 'hostContract', 'renderer', 'fallback'] as $strField) {
            if (! is_string($data[$strField]) || $data[$strField] === '') {
                throw new TrustException('invalid_field_type', 'verify_block_data', "Field {$strField} must be a non-empty string.", 400, ['field' => $strField]);
            }
        }
        if (! CanonicalJson::isJsonList($data['allowedProfiles'], $types, '/allowedProfiles')) {
            throw new TrustException('invalid_allowed_profiles', 'verify_block_data', 'allowedProfiles must be a JSON array.', 400);
        }
        if (! CanonicalJson::isJsonList($data['permissions'], $types, '/permissions')) {
            throw new TrustException('invalid_permissions', 'verify_block_data', 'permissions must be a JSON array.', 400);
        }
        if (! CanonicalJson::isJsonList($data['fields'], $types, '/fields')) {
            throw new TrustException('invalid_fields', 'verify_block_data', 'fields must be a JSON array.', 400);
        }
        if (! CanonicalJson::isJsonObject($data['values'], $types, '/values')) {
            throw new TrustException('invalid_values', 'verify_block_data', 'values must be a JSON object.', 400);
        }

        return $data;
    }
}
