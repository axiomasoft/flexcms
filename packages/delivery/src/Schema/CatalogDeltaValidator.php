<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Introspection\CatalogDeltaValidator as CoreCatalogDeltaValidator;

/**
 * @deprecated Use \CoreX\Schema\Introspection\CatalogDeltaValidator instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreCatalogDeltaValidator::class, CatalogDeltaValidator::class);
