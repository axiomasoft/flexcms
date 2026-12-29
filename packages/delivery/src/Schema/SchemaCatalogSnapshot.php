<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Data\SchemaCatalogSnapshot as CoreSchemaCatalogSnapshot;

/**
 * @deprecated Use \CoreX\Schema\Data\SchemaCatalogSnapshot instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSchemaCatalogSnapshot::class, SchemaCatalogSnapshot::class);
