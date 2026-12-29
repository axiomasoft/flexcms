<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Boundaries;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\PHPStan\Rules\Support\DatabaseCall;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Writes to `sys_*`/`mod_*` tables are only permitted through core contracts
 * (Settings/Audit/ModuleLifecycle/...), never directly from module queries.
 *
 * Contract owners (`parameters.packmanModules.systemTableNamespaces`) are excluded
 * because they implement the legal write path.
 *
 * @implements Rule<CallLike>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NoDirectSystemTableWriteRule implements Rule
{
    private const array WRITE_METHODS = [
        'insert', 'insertgetid', 'insertorignore', 'update', 'updateorinsert',
        'upsert', 'delete', 'truncate',
    ];

    private const array SCHEMA_METHODS = [
        'create', 'table', 'drop', 'dropifexists', 'rename',
    ];

    private const string SYSTEM_TABLE = '/^(?:"?[a-z_][a-z0-9_]*"?\.)?"?((?:sys|mod)_[a-z0-9_]+)"?$/i';

    private const string WRITE_SQL = '/\b(?:insert\s+into|merge\s+into|update|delete\s+from|alter\s+table(?:\s+if\s+exists)?|drop\s+table(?:\s+if\s+exists)?|truncate(?:\s+table)?)\s+(?:only\s+)?(?:"?[a-z_][a-z0-9_]*"?\.)?"?((?:sys|mod)_[a-z0-9_]+)"?/i';

    /**
     * @param  list<string>  $systemTableNamespaces  Namespaces owning core contracts.
     */
    public function __construct(private array $systemTableNamespaces) {}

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
        if ($this->isCoreOwner($scope) || $this->isMigrationFile($scope)) {
            return [];
        }

        $table = $this->writtenSystemTable(node: $node, scope: $scope);

        if ($table === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Direct write to core table "%s" is forbidden (B-10 §7.4 п.9) — use the owning core contract.',
                $table,
            ))
                ->identifier('modules.directSystemTableWrite')
                ->build(),
        ];
    }

    private function writtenSystemTable(CallLike $node, Scope $scope): ?string
    {
        if (! $node instanceof MethodCall && ! $node instanceof StaticCall) {
            return null;
        }

        if (! $node->name instanceof Identifier) {
            return null;
        }

        $method = strtolower($node->name->toString());

        if ($node instanceof StaticCall
            && $node->class instanceof Name
            && strtolower($node->class->getLast()) === 'schema'
            && in_array($method, self::SCHEMA_METHODS, true)
        ) {
            return $this->firstSystemTableArgument(node: $node, scope: $scope);
        }

        if (DatabaseCall::matches($node)) {
            foreach (DatabaseCall::constantStringArguments(node: $node, scope: $scope) as $sql) {
                if (preg_match(self::WRITE_SQL, $sql, $matches) === 1) {
                    return $matches[1];
                }
            }
        }

        if ($node instanceof MethodCall && in_array($method, self::WRITE_METHODS, true)) {
            return $this->systemTableInChain(expr: $node->var, scope: $scope);
        }

        return null;
    }

    private function firstSystemTableArgument(CallLike $node, Scope $scope): ?string
    {
        foreach (DatabaseCall::constantStringArguments(node: $node, scope: $scope) as $value) {
            if (preg_match(self::SYSTEM_TABLE, $value, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * Searches for `->table('sys_...')`/`->from('mod_...')` in the receiver chain of a write call.
     */
    private function systemTableInChain(Expr $expr, Scope $scope): ?string
    {
        while ($expr instanceof MethodCall || $expr instanceof StaticCall) {
            if ($expr->name instanceof Identifier
                && in_array(strtolower($expr->name->toString()), ['table', 'from'], true)
            ) {
                $table = $this->firstSystemTableArgument(node: $expr, scope: $scope);

                if ($table !== null) {
                    return $table;
                }
            }

            $expr = $expr instanceof MethodCall ? $expr->var : null;

            if ($expr === null) {
                return null;
            }
        }

        return null;
    }

    /**
     * Migrations use anonymous `return new class extends Migration {...}` without a namespace
     * (standard package migration convention to avoid colliding with consumer migrations), so
     * `isCoreOwner()` cannot match them by namespace. A migration is the legitimate DDL owner
     * of the `sys_*`/`mod_*` tables it creates, distinct from runtime contracts (Settings/Audit/...).
     */
    private function isMigrationFile(Scope $scope): bool
    {
        return str_contains(str_replace('\\', '/', $scope->getFile()), '/database/migrations/');
    }

    private function isCoreOwner(Scope $scope): bool
    {
        $namespace = $scope->getClassReflection()?->getName() ?? $scope->getNamespace();

        if ($namespace === null) {
            return false;
        }

        return array_any($this->systemTableNamespaces, fn (string $coreNamespace): bool => str_starts_with($namespace, rtrim($coreNamespace, '\\').'\\'));
    }
}
