<?php

declare(strict_types=1);

namespace Flex\Extensions\Data;

use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Kernel\Support\TypedValue;
use stdClass;

/** Identity and signing constraints for a purchase. Expiration and revocation are checked under lock. */
final readonly class PackagePurchase
{
    public function __construct(
        public string $packageId,
        public string $version,
        public string $publisher,
        public string $digest,
        public string $entitlementId,
        public string $profile,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new ExtensionException('digest', 422);
        }
    }

    public function matches(self $other): bool
    {
        return $this->packageId === $other->packageId
            && $this->version === $other->version
            && $this->publisher === $other->publisher
            && $this->digest === $other->digest
            && $this->entitlementId === $other->entitlementId
            && $this->profile === $other->profile;
    }

    public static function fromRow(stdClass $row): self
    {
        return new self(
            TypedValue::text($row->package_id, true),
            TypedValue::text($row->version, true),
            TypedValue::text($row->publisher, true),
            TypedValue::text($row->receipt_digest, true),
            TypedValue::text($row->entitlement_id, true),
            TypedValue::text($row->profile, true),
        );
    }
}
