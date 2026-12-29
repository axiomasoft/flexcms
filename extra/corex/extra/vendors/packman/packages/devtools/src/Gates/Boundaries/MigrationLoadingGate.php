<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Boundaries;

use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast\Bool_ as BoolCast;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Requires ServiceProviders calling loadMigrationsFrom() to guard on packman.schema.auto_load_migrations or SchemaMigrationGuard.
 */
#[Api(since: '1.0')]
final readonly class MigrationLoadingGate implements QualityGate
{
    public const string CONFIG_KEY = 'packman.schema.auto_load_migrations';

    private GateFileWalker $walker;

    public function __construct()
    {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'migration-loading';
    }

    public function category(): string
    {
        return 'boundaries';
    }

    public function description(): string
    {
        return 'Requires ServiceProviders calling loadMigrationsFrom() to guard on packman.schema.auto_load_migrations or SchemaMigrationGuard.';
    }

    public function run(GateContext $context): GateResult
    {
        $violations = [];
        $finder = new NodeFinder;
        $checked = 0;

        foreach ($context->config->packages as $package) {
            if ($package->devOnly) {
                continue;
            }

            $srcDir = $context->packageDirectory($package).'/src';
            $phpFiles = $this->walker->phpFiles($srcDir);

            foreach ($phpFiles as $file) {
                $raw = $this->walker->rawContents($file);

                if ($raw === null || (! str_ends_with($file, 'ServiceProvider.php') && ! str_contains($raw, 'ServiceProvider'))) {
                    continue;
                }

                $ast = $this->walker->resolvedAst($file);

                if ($ast === null) {
                    continue;
                }

                /** @var list<Class_> $classes */
                $classes = $finder->findInstanceOf($ast, Class_::class);

                foreach ($classes as $class) {
                    if (! $this->isServiceProvider($class, $file)) {
                        continue;
                    }

                    $checked++;
                    $rel = $this->walker->relativePath($context->rootPath, $file);

                    foreach ($class->getMethods() as $method) {
                        $this->inspectMethod(
                            method: $method,
                            packageName: $package->name,
                            relPath: $rel,
                            packagePhpFiles: $phpFiles,
                            violations: $violations,
                        );
                    }
                }
            }
        }

        return $violations === []
            ? GateResult::pass($this->id(), $this->category(), [sprintf('Verified migration loading discipline across %d service providers.', $checked)])
            : GateResult::fail($this->id(), $this->category(), $violations);
    }

    private function isServiceProvider(Class_ $class, string $file): bool
    {
        if ($class->name !== null && str_ends_with($class->name->toString(), 'ServiceProvider')) {
            return true;
        }

        if ($class->extends instanceof Name) {
            $parent = $class->extends->toString();

            if ($parent === ServiceProvider::class || $class->extends->getLast() === 'ServiceProvider') {
                return true;
            }
        }

        return str_ends_with($file, 'ServiceProvider.php');
    }

    /**
     * @param  list<string>  $packagePhpFiles
     * @param  list<string>  $violations
     */
    private function inspectMethod(
        ClassMethod $method,
        string $packageName,
        string $relPath,
        array $packagePhpFiles,
        array &$violations,
    ): void {
        if ($method->stmts === null) {
            return;
        }

        $unguardedLines = $this->findUnguardedCallLines($method->stmts, false, $packagePhpFiles);

        foreach ($unguardedLines as $line) {
            $violations[] = sprintf(
                '[%s] Unguarded loadMigrationsFrom() call in %s:%d; guard on %s or SchemaMigrationGuard.',
                $packageName,
                $relPath,
                $line,
                self::CONFIG_KEY,
            );
        }
    }

    /**
     * @param  array<Stmt>  $stmts
     * @param  list<string>  $packagePhpFiles
     * @param  array<string, array{when_true: bool, when_false: bool}>  $varGuards
     * @param  (callable(Node): bool)|null  $matchesTarget
     * @return list<int>
     */
    private function findUnguardedCallLines(
        array $stmts,
        bool $guarded,
        array $packagePhpFiles,
        array &$varGuards = [],
        ?callable $matchesTarget = null,
    ): array {
        $matchesTarget ??= static fn (Node $node): bool => $node instanceof MethodCall
            && $node->name instanceof Identifier
            && strtolower($node->name->toString()) === 'loadmigrationsfrom';

        $lines = [];
        $effectiveGuard = $guarded;
        $localVars = &$varGuards;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof If_) {
                $this->invalidateWrites($stmt->cond, $localVars);
                $condRequiresEnabled = self::impliesEnabledWhenTrue($stmt->cond, $localVars);
                $condFalseRequiresEnabled = self::impliesEnabledWhenFalse($stmt->cond, $localVars);
                $thenVars = $localVars;
                $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->stmts, $effectiveGuard || $condRequiresEnabled, $packagePhpFiles, $thenVars, $matchesTarget));

                if ($condFalseRequiresEnabled && $stmt->else === null && $stmt->elseifs === [] && $this->alwaysTerminates($stmt->stmts)) {
                    $effectiveGuard = true;

                    continue;
                }

                $continuing = [];

                if (! $this->alwaysTerminates($stmt->stmts)) {
                    $continuing[] = $thenVars;
                }
                $priorFalseImpliesEnabled = $condFalseRequiresEnabled;

                foreach ($stmt->elseifs as $elseif) {
                    $this->invalidateWrites($elseif->cond, $localVars);
                    $elseifGuarded = $effectiveGuard || $priorFalseImpliesEnabled || self::impliesEnabledWhenTrue($elseif->cond, $localVars);
                    $priorFalseImpliesEnabled = $priorFalseImpliesEnabled || self::impliesEnabledWhenFalse($elseif->cond, $localVars);
                    $elseifVars = $localVars;
                    $lines = array_merge($lines, $this->findUnguardedCallLines($elseif->stmts, $elseifGuarded, $packagePhpFiles, $elseifVars, $matchesTarget));

                    if (! $this->alwaysTerminates($elseif->stmts)) {
                        $continuing[] = $elseifVars;
                    }
                }

                $elseStmts = $stmt->else->stmts ?? [];
                $elseVars = $localVars;
                $lines = array_merge($lines, $this->findUnguardedCallLines($elseStmts, $effectiveGuard || $priorFalseImpliesEnabled, $packagePhpFiles, $elseVars, $matchesTarget));

                if (! $this->alwaysTerminates($elseStmts)) {
                    $continuing[] = $elseVars;
                }
                $localVars = $this->mergeGuards($continuing);

                continue;
            }

            if ($stmt instanceof TryCatch) {
                $tryVars = $localVars;
                $this->invalidateWrites($stmt, $localVars);
                $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->stmts, $effectiveGuard, $packagePhpFiles, $tryVars, $matchesTarget));
                foreach ($stmt->catches as $catch) {
                    $catchVars = $localVars;
                    $lines = array_merge($lines, $this->findUnguardedCallLines($catch->stmts, $effectiveGuard, $packagePhpFiles, $catchVars, $matchesTarget));
                }

                if ($stmt->finally !== null) {
                    $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->finally->stmts, $effectiveGuard, $packagePhpFiles, $localVars, $matchesTarget));
                }

                continue;
            }

            if ($stmt instanceof Foreach_ || $stmt instanceof For_ || $stmt instanceof While_ || $stmt instanceof Do_) {
                $this->invalidateWrites($stmt, $localVars);
                $loopVars = $localVars;
                $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->stmts, $effectiveGuard, $packagePhpFiles, $loopVars, $matchesTarget));

                continue;
            }

            if ($stmt instanceof Switch_) {
                $this->invalidateWrites($stmt, $localVars);
                foreach ($stmt->cases as $case) {
                    $caseVars = $localVars;
                    $lines = array_merge($lines, $this->findUnguardedCallLines($case->stmts, $effectiveGuard, $packagePhpFiles, $caseVars, $matchesTarget));
                }

                continue;
            }

            if ($stmt instanceof Expression && $stmt->expr instanceof Assign && $stmt->expr->var instanceof Variable && is_string($stmt->expr->var->name)) {
                $this->invalidateWrites($stmt->expr->expr, $localVars);

                if (! $effectiveGuard) {
                    $lines = array_merge($lines, $this->scanSubtreeForUnguardedCalls($stmt, $packagePhpFiles, $localVars, $matchesTarget));
                }
                $varName = $stmt->expr->var->name;
                $localVars[$varName] = [
                    'when_true' => self::impliesEnabledWhenTrue($stmt->expr->expr, $localVars),
                    'when_false' => self::impliesEnabledWhenFalse($stmt->expr->expr, $localVars),
                ];

                continue;
            }

            $this->invalidateWrites($stmt, $localVars);

            if ($effectiveGuard) {
                continue;
            }

            $lines = array_merge($lines, $this->scanSubtreeForUnguardedCalls($stmt, $packagePhpFiles, $localVars, $matchesTarget));
        }

        return $lines;
    }

    /**
     * @param  list<array<string, array{when_true: bool, when_false: bool}>>  $branches
     * @return array<string, array{when_true: bool, when_false: bool}>
     */
    private function mergeGuards(array $branches): array
    {
        $merged = array_shift($branches) ?? [];
        foreach ($branches as $branch) {
            foreach ($merged as $name => $guard) {
                $whenTrue = $guard['when_true'] && ($branch[$name]['when_true'] ?? false);
                $whenFalse = $guard['when_false'] && ($branch[$name]['when_false'] ?? false);

                if ($whenTrue || $whenFalse) {
                    $merged[$name] = ['when_true' => $whenTrue, 'when_false' => $whenFalse];
                } else {
                    unset($merged[$name]);
                }
            }
        }

        return $merged;
    }

    /** @param array<string, array{when_true: bool, when_false: bool}> $varGuards */
    private function invalidateWrites(Node $root, array &$varGuards): void
    {
        if ($varGuards === []) {
            return;
        }
        $finder = new NodeFinder;
        foreach ($finder->find($root, static fn (Node $node): bool => $node instanceof Assign || $node instanceof AssignOp
            || $node instanceof AssignRef || $node instanceof PreInc || $node instanceof PostInc
            || $node instanceof PreDec || $node instanceof PostDec || $node instanceof Unset_
            || $node instanceof Foreach_ || $node instanceof Catch_) as $write) {
            $targets = match (true) {
                $write instanceof AssignRef => [$write->var, $write->expr],
                $write instanceof Foreach_ => array_filter([$write->keyVar, $write->valueVar]),
                $write instanceof Unset_ => $write->vars,
                $write instanceof Catch_ => $write->var === null ? [] : [$write->var],
                $write instanceof Assign, $write instanceof AssignOp, $write instanceof PreInc, $write instanceof PostInc,
                $write instanceof PreDec, $write instanceof PostDec => [$write->var],
                default => [],
            };
            foreach ($finder->findInstanceOf($targets, Variable::class) as $variable) {
                if (! is_string($variable->name)) {
                    $varGuards = [];

                    return;
                }
                unset($varGuards[$variable->name]);
            }
        }
    }

    /**
     * @param  list<string>  $packagePhpFiles
     * @param  array<string, array{when_true: bool, when_false: bool}>  $varGuards
     * @param  callable(Node): bool  $matchesTarget
     * @return list<int>
     */
    private function scanSubtreeForUnguardedCalls(Node $root, array $packagePhpFiles, array $varGuards, callable $matchesTarget): array
    {
        $delegationChecker = fn (StaticCall|MethodCall $call, ?Node $argNode): bool => $this->isGuardedDelegatedCall($call, $argNode, $packagePhpFiles);
        $visitor = new class($varGuards, $matchesTarget, $delegationChecker) extends NodeVisitorAbstract
        {
            /** @var list<int> */
            public array $unguardedLines = [];

            /** @var list<Node> */
            private array $stack = [];

            /**
             * @param  array<string, array{when_true: bool, when_false: bool}>  $varGuards
             * @param  callable(Node): bool  $matchesTarget
             * @param  callable(StaticCall|MethodCall, ?Node): bool  $delegationChecker
             */
            public function __construct(
                private readonly array $varGuards,
                private readonly mixed $matchesTarget,
                private readonly mixed $delegationChecker,
            ) {}

            public function enterNode(Node $node): ?int
            {
                if (($this->matchesTarget)($node)) {
                    if (! $this->isGuardedByAncestors()) {
                        $this->unguardedLines[] = $node->getStartLine();
                    }
                }

                $this->stack[] = $node;

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                array_pop($this->stack);

                return null;
            }

            private function isGuardedByAncestors(): bool
            {
                $count = count($this->stack);

                for ($i = $count - 1; $i >= 0; $i--) {
                    $ancestor = $this->stack[$i];
                    $child = $this->stack[$i + 1] ?? null;

                    if ($ancestor instanceof If_ && ! ($child instanceof Else_) && ! ($child instanceof ElseIf_) && $child !== $ancestor->cond) {
                        if (MigrationLoadingGate::impliesEnabledWhenTrue($ancestor->cond, $this->varGuards)) {
                            return true;
                        }
                    }

                    if ($ancestor instanceof ElseIf_ && $child !== $ancestor->cond) {
                        $ifNode = $this->stack[$i - 1] ?? null;
                        $priorFalse = $ifNode instanceof If_ && MigrationLoadingGate::impliesEnabledWhenFalse($ifNode->cond, $this->varGuards);

                        if ($priorFalse || MigrationLoadingGate::impliesEnabledWhenTrue($ancestor->cond, $this->varGuards)) {
                            return true;
                        }
                    }

                    if ($ancestor instanceof Else_) {
                        $ifNode = $this->stack[$i - 1] ?? null;

                        if ($ifNode instanceof If_ && MigrationLoadingGate::impliesEnabledWhenFalse($ifNode->cond, $this->varGuards)) {
                            return true;
                        }
                    }

                    if (($ancestor instanceof BooleanAnd || $ancestor instanceof LogicalAnd) && $child === $ancestor->right) {
                        if (MigrationLoadingGate::impliesEnabledWhenTrue($ancestor->left, $this->varGuards)) {
                            return true;
                        }
                    }

                    if ($ancestor instanceof Ternary) {
                        if ($child === $ancestor->if && MigrationLoadingGate::impliesEnabledWhenTrue($ancestor->cond, $this->varGuards)) {
                            return true;
                        }

                        if ($child === $ancestor->else && MigrationLoadingGate::impliesEnabledWhenFalse($ancestor->cond, $this->varGuards)) {
                            return true;
                        }
                    }

                    if (($ancestor instanceof StaticCall || $ancestor instanceof MethodCall) && ($this->delegationChecker)($ancestor, $child)) {
                        return true;
                    }
                }

                return false;
            }
        };

        $traverser = new NodeTraverser($visitor);
        $traverser->traverse([$root]);

        return $visitor->unguardedLines;
    }

    /** @param list<string> $packagePhpFiles */
    private function isGuardedDelegatedCall(StaticCall|MethodCall $call, ?Node $argNode, array $packagePhpFiles): bool
    {
        if (! ($argNode instanceof Arg) || (! ($argNode->value instanceof Closure) && ! ($argNode->value instanceof ArrowFunction))) {
            return false;
        }

        if (! ($call instanceof StaticCall) || ! ($call->class instanceof Name) || ! ($call->name instanceof Identifier)) {
            return false;
        }

        $argIndex = array_search($argNode, $call->args, true);

        if ($argIndex === false) {
            return false;
        }

        $namedArg = $argNode->name?->toString();
        $methodName = strtolower($call->name->toString());
        $targetShort = $call->class->getLast();
        $targetFull = str_replace('\\', '/', $call->class->toString());
        $finder = new NodeFinder;

        foreach ($packagePhpFiles as $file) {
            $normalized = str_replace('\\', '/', $file);

            if (! str_ends_with($normalized, '/'.$targetShort.'.php') && ! str_contains($normalized, $targetFull.'.php')) {
                continue;
            }

            $ast = $this->walker->resolvedAst($file);

            if ($ast === null) {
                continue;
            }

            /** @var list<ClassMethod> $methods */
            $methods = $finder->findInstanceOf($ast, ClassMethod::class);

            foreach ($methods as $method) {
                if (strtolower($method->name->toString()) !== $methodName || $method->stmts === null) {
                    continue;
                }

                $targetParam = null;

                if ($namedArg !== null) {
                    foreach ($method->params as $param) {
                        if ($param->var instanceof Variable && $param->var->name === $namedArg) {
                            $targetParam = $param;

                            break;
                        }
                    }
                } elseif (is_int($argIndex)) {
                    $targetParam = $method->params[$argIndex] ?? null;
                }

                $callbackVar = $targetParam?->var;

                if (! ($callbackVar instanceof Variable) || ! is_string($callbackVar->name)) {
                    continue;
                }

                if ($this->methodGuardsCallbackInvocation($method->stmts, $callbackVar->name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<Stmt> $stmts */
    private function methodGuardsCallbackInvocation(array $stmts, string $callbackParam): bool
    {
        $matchesCallback = static fn (Node $node): bool => $node instanceof FuncCall
            && $node->name instanceof Variable
            && $node->name->name === $callbackParam;

        if ((new NodeFinder)->findFirst($stmts, $matchesCallback) === null) {
            return false;
        }

        $varGuards = [];

        return $this->findUnguardedCallLines($stmts, false, [], $varGuards, $matchesCallback) === [];
    }

    /**
     * Returns true only when truthiness of $expr mathematically implies auto_load_migrations is enabled (true).
     *
     * @param  array<string, array{when_true: bool, when_false: bool}>  $varGuards
     */
    public static function impliesEnabledWhenTrue(Expr $expr, array $varGuards = []): bool
    {
        if (self::isGuardAtom($expr)) {
            return true;
        }

        if ($expr instanceof Variable && is_string($expr->name)) {
            return $varGuards[$expr->name]['when_true'] ?? false;
        }

        if ($expr instanceof BoolCast) {
            return self::impliesEnabledWhenTrue($expr->expr, $varGuards);
        }

        if ($expr instanceof BooleanNot) {
            return self::impliesEnabledWhenFalse($expr->expr, $varGuards);
        }

        if ($expr instanceof Identical || $expr instanceof Equal) {
            return self::binaryComparisonImpliesEnabled($expr->left, $expr->right, negated: false, expectTrue: true, varGuards: $varGuards);
        }

        if ($expr instanceof NotIdentical || $expr instanceof NotEqual) {
            return self::binaryComparisonImpliesEnabled($expr->left, $expr->right, negated: true, expectTrue: true, varGuards: $varGuards);
        }

        if ($expr instanceof BooleanAnd || $expr instanceof LogicalAnd) {
            return self::impliesEnabledWhenTrue($expr->left, $varGuards) || self::impliesEnabledWhenTrue($expr->right, $varGuards);
        }

        if ($expr instanceof BooleanOr || $expr instanceof LogicalOr) {
            return self::impliesEnabledWhenTrue($expr->left, $varGuards) && self::impliesEnabledWhenTrue($expr->right, $varGuards);
        }

        if ($expr instanceof Ternary && $expr->if !== null) {
            $trueBranchOk = self::boolLiteral($expr->if) === false
                || self::impliesEnabledWhenTrue($expr->cond, $varGuards)
                || self::impliesEnabledWhenTrue($expr->if, $varGuards);
            $falseBranchOk = self::boolLiteral($expr->else) === false
                || self::impliesEnabledWhenFalse($expr->cond, $varGuards)
                || self::impliesEnabledWhenTrue($expr->else, $varGuards);

            return $trueBranchOk && $falseBranchOk;
        }

        return false;
    }

    /**
     * Returns true only when falsiness of $expr mathematically implies auto_load_migrations is enabled (true).
     *
     * @param  array<string, array{when_true: bool, when_false: bool}>  $varGuards
     */
    public static function impliesEnabledWhenFalse(Expr $expr, array $varGuards = []): bool
    {
        if (self::isGuardAtom($expr)) {
            return false;
        }

        if ($expr instanceof Variable && is_string($expr->name)) {
            return $varGuards[$expr->name]['when_false'] ?? false;
        }

        if ($expr instanceof BoolCast) {
            return self::impliesEnabledWhenFalse($expr->expr, $varGuards);
        }

        if ($expr instanceof BooleanNot) {
            return self::impliesEnabledWhenTrue($expr->expr, $varGuards);
        }

        if ($expr instanceof Identical || $expr instanceof Equal) {
            return self::binaryComparisonImpliesEnabled($expr->left, $expr->right, negated: false, expectTrue: false, varGuards: $varGuards);
        }

        if ($expr instanceof NotIdentical || $expr instanceof NotEqual) {
            return self::binaryComparisonImpliesEnabled($expr->left, $expr->right, negated: true, expectTrue: false, varGuards: $varGuards);
        }

        if ($expr instanceof BooleanAnd || $expr instanceof LogicalAnd) {
            return self::impliesEnabledWhenFalse($expr->left, $varGuards) && self::impliesEnabledWhenFalse($expr->right, $varGuards);
        }

        if ($expr instanceof BooleanOr || $expr instanceof LogicalOr) {
            return self::impliesEnabledWhenFalse($expr->left, $varGuards) || self::impliesEnabledWhenFalse($expr->right, $varGuards);
        }

        if ($expr instanceof Ternary && $expr->if !== null) {
            $trueBranchOk = self::boolLiteral($expr->if) === true
                || self::impliesEnabledWhenTrue($expr->cond, $varGuards)
                || self::impliesEnabledWhenFalse($expr->if, $varGuards);
            $falseBranchOk = self::boolLiteral($expr->else) === true
                || self::impliesEnabledWhenFalse($expr->cond, $varGuards)
                || self::impliesEnabledWhenFalse($expr->else, $varGuards);

            return $trueBranchOk && $falseBranchOk;
        }

        return false;
    }

    public static function conditionGuardsMigrations(Expr $expr): bool
    {
        return self::impliesEnabledWhenTrue($expr);
    }

    /** @param array<string, array{when_true: bool, when_false: bool}> $varGuards */
    private static function binaryComparisonImpliesEnabled(Expr $left, Expr $right, bool $negated, bool $expectTrue, array $varGuards): bool
    {
        $leftLit = self::boolLiteral($left);
        $rightLit = self::boolLiteral($right);

        if ($leftLit !== null && $rightLit === null) {
            $target = $right;
            $lit = $leftLit;
        } elseif ($rightLit !== null && $leftLit === null) {
            $target = $left;
            $lit = $rightLit;
        } else {
            return false;
        }

        $matchesWhenTargetTrue = $negated ? ! $lit : $lit;
        $needTargetTrue = $expectTrue ? $matchesWhenTargetTrue : ! $matchesWhenTargetTrue;

        return $needTargetTrue
            ? self::impliesEnabledWhenTrue($target, $varGuards)
            : self::impliesEnabledWhenFalse($target, $varGuards);
    }

    private static function boolLiteral(Expr $expr): ?bool
    {
        if ($expr instanceof ConstFetch) {
            $name = strtolower($expr->name->toString());

            if ($name === 'true') {
                return true;
            }

            if ($name === 'false') {
                return false;
            }
        }

        return null;
    }

    private static function isGuardAtom(Expr $expr): bool
    {
        if ($expr instanceof FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'config') {
            $firstArg = $expr->getArgs()[0] ?? null;

            return $firstArg !== null && $firstArg->value instanceof String_ && $firstArg->value->value === self::CONFIG_KEY;
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $classShort = $expr->class->getLast();
            $method = strtolower($expr->name->toString());

            if ($classShort === 'SchemaMigrationGuard' && in_array($method, ['isenabled', 'shouldautoload'], true)) {
                return true;
            }

            if ($classShort === 'Config' && in_array($method, ['get', 'boolean'], true)) {
                $firstArg = $expr->getArgs()[0] ?? null;

                return $firstArg !== null && $firstArg->value instanceof String_ && $firstArg->value->value === self::CONFIG_KEY;
            }
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Identifier && in_array(strtolower($expr->name->toString()), ['get', 'boolean'], true)) {
            $firstArg = $expr->getArgs()[0] ?? null;

            return $firstArg !== null && $firstArg->value instanceof String_ && $firstArg->value->value === self::CONFIG_KEY;
        }

        return false;
    }

    /** @param array<Stmt> $stmts */
    private function alwaysTerminates(array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                return true;
            }

            if ($stmt instanceof Expression && $stmt->expr instanceof Throw_) {
                return true;
            }
        }

        return false;
    }
}
