<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Boundaries;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\PHPStan\Rules\Support\DatabaseCall;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A module must never touch tables belonging to a foreign prefix directly —
 * only through the owning module's contracts.
 *
 * Ownership comes from `parameters.packmanModules.modulePrefixes`
 * (module PSR-4 namespace -> manifest `tablePrefix`): because a file cannot be
 * statically mapped back to its manifest, the map is declared in the package's
 * neon config. Code outside this map (core, tests, app) is skipped with zero
 * false positives.
 *
 * @implements Rule<CallLike>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NoForeignPrefixSqlRule implements Rule
{
    /** Core prefixes — no module may touch these tables directly. */
    private const array CORE_PREFIXES = ['sys', 'mod'];

    /**
     * Methods whose first string argument is the ENTIRE table name (not raw SQL):
     * `DB::table()`/`Schema::*`. Matched as a full literal rather than regex-scanned.
     */
    private const array TABLE_NAME_METHODS = ['table', 'from', 'create', 'drop', 'dropifexists', 'hastable', 'rename'];

    /**
     * @param  array<string, string>  $modulePrefixes  Module PSR-4 namespace => tablePrefix.
     */
    public function __construct(private array $modulePrefixes) {}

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
        $ownPrefix = $this->ownPrefix($scope);

        if ($ownPrefix === null || ! DatabaseCall::matches($node)) {
            return [];
        }

        $known = array_values(array_unique([...self::CORE_PREFIXES, ...array_values($this->modulePrefixes)]));
        $errors = [];
        $tables = $this->isTableNameCall($node)
            ? $this->foreignTableLiterals(node: $node, scope: $scope, ownPrefix: $ownPrefix, knownPrefixes: $known)
            : $this->foreignTablesInSql(node: $node, scope: $scope, ownPrefix: $ownPrefix, knownPrefixes: $known);

        foreach ($tables as $table) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'Direct DB access to table "%s" of a foreign prefix (module owns "%s_") is forbidden (B-10 §7.4 п.9) — go through the owner\'s contract.',
                $table,
                $ownPrefix,
            ))
                ->identifier('modules.foreignPrefixSql')
                ->build();
        }

        return $errors;
    }

    /**
     * `DB::table('x')`/`Schema::create('x', ...)` etc. — the first string argument
     * is the entire table name and is checked directly without SQL position scanning.
     */
    private function isTableNameCall(CallLike $node): bool
    {
        $name = null;

        if ($node instanceof StaticCall && $node->name instanceof Identifier) {
            $name = $node->name->toString();
        } elseif ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $name = $node->name->toString();
        }

        return $name !== null && in_array(strtolower($name), self::TABLE_NAME_METHODS, true);
    }

    /**
     * @param  list<string>  $knownPrefixes
     * @return list<string>
     */
    private function foreignTableLiterals(CallLike $node, Scope $scope, string $ownPrefix, array $knownPrefixes): array
    {
        $args = $node->getArgs();

        if ($args === []) {
            return [];
        }

        // Only the first argument — the second/third arguments of Schema::rename()/create() are not table names.
        $tables = [];

        foreach ($scope->getType($args[0]->value)->getConstantStrings() as $constantString) {
            $table = $constantString->getValue();

            if (preg_match('/^(?:"?[a-z_][a-z0-9_]*"?\.)?"?(([a-z][a-z0-9]{0,6})_[a-z0-9_]+)"?$/i', $table, $m) !== 1) {
                continue;
            }

            $tableName = $m[1];
            $prefix = strtolower($m[2]);

            if ($prefix !== $ownPrefix && in_array($prefix, $knownPrefixes, true)) {
                $tables[] = $tableName;
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * Raw-SQL methods (`DB::select`/`DB::statement`/...): a foreign prefix is detected ONLY
     * in a table-name position — the token immediately following `FROM`/`JOIN`/`INTO`/`MERGE INTO`/`UPDATE`/`TABLE`.
     * Any other occurrence of `xx_yyy` (column, alias, string value) is allowed.
     *
     * @param  list<string>  $knownPrefixes
     * @return list<string>
     */
    private function foreignTablesInSql(CallLike $node, Scope $scope, string $ownPrefix, array $knownPrefixes): array
    {
        $tables = [];

        foreach (DatabaseCall::constantStringArguments(node: $node, scope: $scope) as $sql) {
            if (preg_match_all(
                '/\b(?:FROM|JOIN|MERGE\s+INTO|INTO|UPDATE|TABLE(?:\s+IF\s+EXISTS)?)\s+(?:ONLY\s+)?(?:"?[a-z_][a-z0-9_]*"?\.)?"?(([a-z][a-z0-9]{0,6})_[a-z0-9_]+)\b"?/i',
                $sql,
                $matches,
                PREG_SET_ORDER,
            ) === false) {
                continue;
            }

            foreach ($matches as $match) {
                $table = $match[1];
                $prefix = strtolower($match[2]);

                if ($prefix !== $ownPrefix && in_array($prefix, $knownPrefixes, true)) {
                    $tables[] = $table;
                }
            }
        }

        return array_values(array_unique($tables));
    }

    private function ownPrefix(Scope $scope): ?string
    {
        $namespace = $scope->getClassReflection()?->getName() ?? $scope->getNamespace();

        if ($namespace === null) {
            return null;
        }

        foreach ($this->modulePrefixes as $moduleNamespace => $prefix) {
            if (str_starts_with($namespace, rtrim($moduleNamespace, '\\').'\\')) {
                return $prefix;
            }
        }

        return null;
    }
}
