<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\CompareSchema as CoreCompareSchema;

/**
 * @deprecated Use \CoreX\Schema\Execution\CompareSchema instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreCompareSchema::class, CompareSchema::class);
