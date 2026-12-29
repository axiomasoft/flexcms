<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Analysis\PlanIndexValidator as CorePlanIndexValidator;

/**
 * @deprecated Use \CoreX\Schema\Analysis\PlanIndexValidator instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CorePlanIndexValidator::class, PlanIndexValidator::class);
