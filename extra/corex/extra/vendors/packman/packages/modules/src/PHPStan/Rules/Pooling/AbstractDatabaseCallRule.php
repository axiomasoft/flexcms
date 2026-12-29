<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Pooling;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\PHPStan\Rules\Support\DatabaseCall;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Base rule inspecting constant SQL string arguments in DB/Schema calls.
 *
 * Prohibitions are intentionally stricter than specific pooler capabilities:
 * PgBouncer >= 1.21 with `max_prepared_statements` supports protocol-level
 * PREPARE, and NOTIFY (without LISTEN) survives transaction pooling. Core
 * forbids them unconditionally so module code never depends on pooler versions
 * or configuration.
 *
 * @implements Rule<CallLike>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
abstract class AbstractDatabaseCallRule implements Rule
{
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @param  CallLike  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! DatabaseCall::matches($node)) {
            return [];
        }

        $errors = [];

        foreach (DatabaseCall::constantStringArguments(node: $node, scope: $scope) as $sql) {
            if (! $this->isViolation($sql)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message($this->message())
                ->identifier($this->identifier())
                ->build();
        }

        return $errors;
    }

    abstract protected function isViolation(string $sql): bool;

    abstract protected function message(): string;

    abstract protected function identifier(): string;

    /**
     * @return list<string>
     */
    protected function statements(string $sql): array
    {
        return DatabaseCall::statements($sql);
    }
}
