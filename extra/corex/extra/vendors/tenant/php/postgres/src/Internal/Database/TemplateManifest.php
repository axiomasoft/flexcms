<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Packman\Attributes\Internal;
use stdClass;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Internal\Crypto\Base64Url;

use function hash;
use function hash_equals;
use function is_array;
use function is_string;
use function preg_match;
use function sodium_crypto_sign_verify_detached;
use function strlen;

use const SODIUM_CRYPTO_SIGN_BYTES;
use const SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;

/** @internal */
#[Internal]
final readonly class TemplateManifest
{
    /** @param array<string, mixed> $payload */
    private function __construct(
        public array $payload,
        public string $signature,
        public string $trustedKeyId,
    ) {}

    /** @param array<string, mixed> $manifest */
    public static function fromConfig(array $manifest): self
    {
        if (! isset($manifest['payload'], $manifest['signature'], $manifest['trusted_key_id'])
            || ! is_array($manifest['payload'])
            || ! is_string($manifest['signature'])
            || ! is_string($manifest['trusted_key_id'])) {
            throw new TemplateIntegrityException('The configured template manifest is malformed.');
        }

        foreach (array_keys($manifest['payload']) as $key) {
            if (! is_string($key)) {
                throw new TemplateIntegrityException('The template manifest payload must have named fields.');
            }
        }

        return new self(
            payload: array_filter($manifest['payload'], is_string(...), ARRAY_FILTER_USE_KEY),
            signature: $manifest['signature'],
            trustedKeyId: $manifest['trusted_key_id'],
        );
    }

    /** @param array<string, string> $trustedKeys */
    public function assertTrusted(array $trustedKeys, SchemaCatalogueSerializer $serializer): void
    {
        $key = $trustedKeys[$this->trustedKeyId] ?? null;

        if (! is_string($key) || $key === '') {
            throw new TemplateIntegrityException('The template manifest key is not trusted.');
        }

        $signature = Base64Url::decode($this->signature, 'The template manifest has invalid base64url data.');
        $publicKey = Base64Url::decode($key, 'The template manifest has invalid base64url data.');
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TemplateIntegrityException('The template manifest has malformed cryptographic bytes.');
        }
        $payload = $serializer->encode($this->payload);
        $message = "tenant-template-manifest/v1\0".$payload;

        if (! sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
            throw new TemplateIntegrityException('The template manifest signature is invalid.');
        }
    }

    public function digest(SchemaCatalogueSerializer $serializer): string
    {
        return hash('sha256', $serializer->encode($this->payload));
    }

    public function assertMatches(object $template, string $actualHash): void
    {
        if (! $template instanceof stdClass) {
            throw new TemplateIntegrityException('The template row is malformed.');
        }
        $expected = $this->payload['canonical_schema_sha256'] ?? null;

        if (! is_string($expected) || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1
            || ! is_string($this->payload['template_id'] ?? null)
            || ! isset($this->payload['template_version'])
            || ! is_string($template->id ?? null)
            || ! is_string($template->schema_hash ?? null)
            || $this->payload['template_id'] !== $template->id
            || DatabaseValue::integer($this->payload['template_version']) !== DatabaseValue::integer($template->version)
            || ! hash_equals($expected, $template->schema_hash)
            || ! hash_equals($expected, $actualHash)) {
            throw new TemplateIntegrityException('The expected, recorded and actual template hashes must match.');
        }
    }
}
