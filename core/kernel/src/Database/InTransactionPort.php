<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use Attribute;

/**
 * Marks a cross-module port or method as explicitly authorized to participate in an active
 * database transaction when also listed in the host in-transaction allowlist manifest.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class InTransactionPort
{
    public function __construct(
        public string $rationale = '',
    ) {}
}
