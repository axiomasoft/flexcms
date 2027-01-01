<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Trust\Verify\BlockDataVerifier;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\EnvelopeVerifier;

final class PackageStore
{
    public function __construct(
        private readonly PackageStoreOptions $options,
        private readonly string $appBasePath = '',
    ) {}

    private function root(): string
    {
        $root = $this->options->storageRoot;
        $basePath = $this->appBasePath !== '' ? $this->appBasePath : base_path();
        if ($root === '' || realpath($root) !== $root || ! is_dir($root) || $root === '/'
            || str_starts_with($root.'/', $basePath.'/') || (fileperms($root) & 0077) !== 0) {
            throw new ExtensionException('storage', 503);
        }

        return $root;
    }

    /**
     * Verifies a signed declarative `block-data.v1` package bytes payload.
     * Rejects any DDL, migration, PHP, script, or non-empty permissions before activation.
     *
     * @return array<string, mixed>
     */
    public function verifyDataPackage(string $bytes, TrustRoots $roots, \stdClass $purchase): array
    {
        $digest = $purchase->receipt_digest ?? ($purchase->digest ?? null);
        if (! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new ExtensionException('digest', 422);
        }
        if (strlen($bytes) > 16384 || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new ExtensionException('digest', 422);
        }

        $payload = (new EnvelopeVerifier($roots))->verify($bytes, VerificationPurpose::BlockData);
        $data = (new BlockDataVerifier)->verify($payload);
        HandlerPolicy::assertNoDataPackageDdl($data);

        $expectedPublisher = property_exists($purchase, 'publisher') && is_string($purchase->publisher) ? $purchase->publisher : '';
        $expectedPackage = property_exists($purchase, 'package_id') && is_string($purchase->package_id) ? $purchase->package_id : '';
        $expectedVersion = property_exists($purchase, 'version') && is_string($purchase->version) ? $purchase->version : '';
        $expectedProfile = property_exists($purchase, 'profile') && is_string($purchase->profile) ? $purchase->profile : 'cms';

        $fields = $data['fields'] ?? null;
        $values = $data['values'] ?? null;
        $field = is_array($fields) ? ($fields[0] ?? null) : null;
        $caption = is_array($values) ? ($values['caption'] ?? null) : null;

        if (! is_string($caption) || preg_match('/<\?php|<\?=|\b(?:CREATE|DROP|ALTER|TRUNCATE)\s+TABLE\b/i', $caption) === 1) {
            throw new ExtensionException('data_package_ddl_forbidden', 422, 'Executable code or SQL DDL detected in data package caption.');
        }

        $allowedProfiles = $data['allowedProfiles'] ?? null;
        $packageId = $data['packageId'] ?? null;
        $version = $data['version'] ?? null;

        if (($expectedPublisher !== '' && $payload->issuer !== $expectedPublisher)
            || ($expectedPackage !== '' && $packageId !== $expectedPackage)
            || ($expectedVersion !== '' && $version !== $expectedVersion)
            || ($data['renderer'] ?? null) !== 'notice.v1'
            || ($data['hostContract'] ?? null) !== 'extension.v1'
            || ($data['fallback'] ?? null) !== 'pickup-info-link'
            || ! is_array($allowedProfiles)
            || ! in_array($expectedProfile, $allowedProfiles, true)
            || ! array_all($allowedProfiles, static fn (mixed $profile): bool => in_array($profile, ['cms', 'store'], true))
            || ($data['permissions'] ?? null) !== []
            || ! is_string($packageId) || preg_match('/^[a-z][a-z0-9.-]{1,95}$/D', $packageId) !== 1
            || ! is_string($version) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) !== 1
            || ! is_array($fields) || count($fields) !== 1
            || ! is_array($field) || count($field) !== 4
            || ($field['key'] ?? null) !== 'caption' || ($field['type'] ?? null) !== 'plainText'
            || ($field['required'] ?? null) !== true || ($field['maxLength'] ?? null) !== 80
            || count($values) !== 1
            || trim($caption) === ''
            || preg_match('/^[\p{L}\p{N} .,!?()–—«»-]{1,80}$/uD', $caption) !== 1) {
            throw new ExtensionException('package', 422);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function read(\stdClass $purchase, bool $fetch = false, ?TrustRoots $roots = null): array
    {
        $digest = $purchase->receipt_digest ?? ($purchase->digest ?? null);
        if (! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new ExtensionException('digest', 422);
        }
        $target = $this->root()."/$digest.json";
        $source = $target;
        if ($fetch && ! file_exists($target)) {
            $catalog = $this->options->catalogRoot;
            if ($catalog === null || $catalog === '' || realpath($catalog) !== $catalog || ! is_dir($catalog)) {
                throw new ExtensionException('offline', 503);
            }
            $source = "$catalog/$digest.json";
        }
        if (is_link($source) || ! is_file($source) || ! is_readable($source)) {
            throw new ExtensionException('digest', 422);
        }
        $bytes = file_get_contents($source, false, null, 0, 16385);
        if ($bytes === false || strlen($bytes) > 16384 || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new ExtensionException('digest', 422);
        }

        if (! $roots instanceof TrustRoots) {
            $trust = $this->options->trustFile;
            if ($trust === '' || is_link($trust) || ! is_file($trust) || ! is_readable($trust)) {
                throw new ExtensionException('package', 422);
            }
            $trustBytes = file_get_contents($trust);
            if ($trustBytes === false) {
                throw new ExtensionException('package', 422);
            }
            $roots = TrustRoots::fromArray(json_decode($trustBytes, true, flags: JSON_THROW_ON_ERROR));
        }

        $data = $this->verifyDataPackage($bytes, $roots, $purchase);

        if ($source !== $target) {
            $tmp = $target.'.'.bin2hex(random_bytes(8));
            try {
                if (file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)
                    || hash_file('sha256', $tmp) !== $digest || ! rename($tmp, $target)) {
                    throw new ExtensionException('storage', 503);
                }
            } finally {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }

        return $data;
    }
}
