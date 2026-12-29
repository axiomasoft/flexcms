<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\ApplySchema as CoreApplySchema;

/**
 * @deprecated Use \CoreX\Schema\Execution\ApplySchema instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreApplySchema::class, ApplySchema::class);
