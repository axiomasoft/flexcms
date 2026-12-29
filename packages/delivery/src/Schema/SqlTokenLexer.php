<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use CoreX\Schema\Analysis\SqlTokenLexer as CoreSqlTokenLexer;

/**
 * @deprecated Use \CoreX\Schema\Analysis\SqlTokenLexer instead. Kept as a compatibility proxy until P04 removes packages/delivery.
 */
class_alias(CoreSqlTokenLexer::class, SqlTokenLexer::class);
