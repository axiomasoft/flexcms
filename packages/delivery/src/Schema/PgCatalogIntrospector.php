<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Introspection\PgCatalogIntrospector as CorePgCatalogIntrospector;

/**
 * @deprecated Use \CoreX\Schema\Introspection\PgCatalogIntrospector instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CorePgCatalogIntrospector::class, PgCatalogIntrospector::class);
