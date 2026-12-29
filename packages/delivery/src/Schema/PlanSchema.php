<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\PlanSchema as CorePlanSchema;

/**
 * @deprecated Use \CoreX\Schema\Execution\PlanSchema instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CorePlanSchema::class, PlanSchema::class);
