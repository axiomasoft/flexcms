<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Execution\DisposableDatabaseGuard as CoreDisposableDatabaseGuard;

/**
 * @deprecated Use \CoreX\Schema\Execution\DisposableDatabaseGuard instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreDisposableDatabaseGuard::class, DisposableDatabaseGuard::class);
