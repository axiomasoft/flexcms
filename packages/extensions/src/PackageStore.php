<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Delivery\Trust\BlockDataVerifier;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Sites\Denied;

final class PackageStore
{
    private function root(): string
    {
        $root = getenv('FLEXCMS_EXTENSION_STORAGE');
        if ($root === false || $root === '' || realpath($root) !== $root || ! is_dir($root) || $root === '/'
            || str_starts_with($root.'/', base_path().'/') || (fileperms($root) & 0077) !== 0) {
            throw new Denied('storage');
        }

        return $root;
    }

    /** @return array<string, mixed> */
    public function read(\stdClass $purchase, bool $fetch = false): array
    {
        $digest = $purchase->digest;
        if (! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new Denied('digest');
        }
        $target = $this->root()."/$digest.json";
        $source = $target;
        if ($fetch && ! file_exists($target)) {
            $catalog = getenv('FLEXCMS_EXTENSION_CATALOG');
            if ($catalog === false || $catalog === '' || realpath($catalog) !== $catalog || ! is_dir($catalog)) {
                throw new Denied('offline');
            }
            $source = "$catalog/$digest.json";
        }
        if (is_link($source) || ! is_file($source) || ! is_readable($source)) {
            throw new Denied('digest');
        }
        $bytes = file_get_contents($source, false, null, 0, 16385);
        if ($bytes === false || strlen($bytes) > 16384 || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new Denied('digest');
        }
        $trustEnv = getenv('FLEXCMS_EXTENSION_TRUST');
        $trust = ($trustEnv !== false && $trustEnv !== '') ? $trustEnv : base_path('bootstrap/trust.json');
        $trustBytes = file_get_contents($trust);
        if ($trustBytes === false) {
            throw new Denied('package');
        }
        $roots = TrustRoots::fromArray(json_decode($trustBytes, true, flags: JSON_THROW_ON_ERROR));
        $payload = (new EnvelopeVerifier($roots))->verify($bytes, VerificationPurpose::BlockData);
        $data = (new BlockDataVerifier)->verify($payload);
        $field = $data['fields'][0] ?? null;
        $caption = $data['values']['caption'] ?? null;
        if ($payload->issuer !== $purchase->publisher || $data['packageId'] !== $purchase->package_id
            || $data['version'] !== $purchase->version || $data['renderer'] !== 'notice.v1'
            || $data['hostContract'] !== 'extension.v1' || $data['fallback'] !== 'pickup-info-link'
            || ! in_array($purchase->profile, $data['allowedProfiles'], true)
            || ! array_all($data['allowedProfiles'], static fn (mixed $profile): bool => in_array($profile, ['cms', 'store'], true))
            || $data['permissions'] !== [] || preg_match('/^[a-z][a-z0-9.-]{1,95}$/D', $data['packageId']) !== 1
            || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $data['version']) !== 1
            || count($data['fields']) !== 1 || ! is_array($field) || count($field) !== 4
            || ($field['key'] ?? null) !== 'caption' || ($field['type'] ?? null) !== 'plainText'
            || ($field['required'] ?? null) !== true || ($field['maxLength'] ?? null) !== 80
            || count($data['values']) !== 1 || ! is_string($caption) || trim($caption) === ''
            || preg_match('/^[\p{L}\p{N} .,!?()–—«»-]{1,80}$/uD', $caption) !== 1) {
            throw new Denied('package');
        }
        if ($source !== $target) {
            $tmp = $target.'.'.bin2hex(random_bytes(8));
            try {
                if (file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)
                    || hash_file('sha256', $tmp) !== $digest || ! rename($tmp, $target)) {
                    throw new Denied('storage');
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
