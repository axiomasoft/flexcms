<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

/**
 * Supported PostgreSQL transaction isolation levels.
 */
enum IsolationLevel: string
{
    case ReadCommitted = 'READ COMMITTED';
    case RepeatableRead = 'REPEATABLE READ';
    case Serializable = 'SERIALIZABLE';
    case ReadUncommitted = 'READ UNCOMMITTED';

    public function statement(bool $readOnly = false): string
    {
        return 'SET TRANSACTION ISOLATION LEVEL '.$this->value.($readOnly ? ', READ ONLY' : '');
    }
}
