<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Contracts;

use CoreX\Schema\Contracts\VendorMigrationResolver as CoreVendorMigrationResolver;

/**
 * @deprecated Use \CoreX\Schema\Contracts\VendorMigrationResolver instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreVendorMigrationResolver::class, VendorMigrationResolver::class);
