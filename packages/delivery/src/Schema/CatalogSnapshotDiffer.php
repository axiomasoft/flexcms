<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Introspection\CatalogSnapshotDiffer as CoreCatalogSnapshotDiffer;

/**
 * @deprecated Use \CoreX\Schema\Introspection\CatalogSnapshotDiffer instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreCatalogSnapshotDiffer::class, CatalogSnapshotDiffer::class);
