<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Scope;

/**
 * Supported row-level isolation scope traversal modes.
 */
enum ScopeMode: string
{
    case Scoped = 'scoped';
    case HoldingSubtree = 'holding_subtree';
    case HoldingAll = 'holding_all';
    case System = 'system';

    public function isSystem(): bool
    {
        return $this === self::System;
    }

    public function allowsMultiScope(): bool
    {
        return $this === self::HoldingSubtree || $this === self::HoldingAll;
    }
}
