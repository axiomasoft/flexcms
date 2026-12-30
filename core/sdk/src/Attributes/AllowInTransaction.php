<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

use Attribute;

/**
 * Marks a local-only operation that is explicitly permitted to be dispatched
 * while a database transaction is already open (`transactionLevel() > 0`).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AllowInTransaction
{
    public function __construct(
        public string $reason = '',
    ) {}
}
