<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Support;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

/**
 * Detects database calls (`DB::`/`Schema::` and methods taking SQL arguments)
 * and extracts constant string arguments. Shared helper for packman/modules lint rules.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DatabaseCall
{
    /** Facades where any static call is treated as a database access. */
    private const array FACADES = ['db', 'schema'];

    /** Methods whose string arguments are treated as SQL on any receiver. */
    private const array SQL_METHODS = [
        'statement', 'unprepared', 'raw', 'select', 'selectone', 'selectresultsets',
        'scalar', 'cursor', 'exec', 'query', 'prepare', 'insert', 'update', 'delete',
    ];

    public static function matches(CallLike $node): bool
    {
        if ($node instanceof StaticCall && $node->class instanceof Name && self::isFacade($node->class)) {
            return true;
        }

        if (! $node instanceof MethodCall && ! $node instanceof StaticCall) {
            return false;
        }

        return $node->name instanceof Identifier
            && in_array(strtolower($node->name->toString()), self::SQL_METHODS, true);
    }

    public static function isFacade(Name $class): bool
    {
        return in_array(strtolower($class->getLast()), self::FACADES, true);
    }

    /**
     * Constant string arguments of a call (literals, literal concatenations, constants).
     *
     * @return list<string>
     */
    public static function constantStringArguments(CallLike $node, Scope $scope): array
    {
        $strings = [];

        foreach ($node->getArgs() as $arg) {
            foreach ($scope->getType($arg->value)->getConstantStrings() as $constantString) {
                $strings[] = $constantString->getValue();
            }
        }

        return $strings;
    }

    /**
     * Splits SQL into individual statements so `UPDATE t SET x=1` is not mistaken for `SET`.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $statements = [];

        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);

            if ($statement !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }
}
