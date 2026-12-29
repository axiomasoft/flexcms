<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Persistence;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Packman\Attributes\Internal;

/** Keeps the correlated range predicate while quoting configured identifiers. */
#[Internal]
final readonly class UnreadRangeExpression implements Expression
{
    public function __construct(private string $messagesTable, private string $membersTable) {}

    public function getValue(Grammar $grammar): string
    {
        return $grammar->wrap($this->messagesTable.'.position').' > COALESCE('.$grammar->wrap($this->membersTable.'.last_read_position').', 0)';
    }
}
