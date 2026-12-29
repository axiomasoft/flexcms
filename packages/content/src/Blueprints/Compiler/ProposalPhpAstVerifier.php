<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Verifies any Blueprint TypeDefinition PHP source purely via nikic/php-parser AST inspection
 * and round-trip CompileType planDigest comparison — zero dynamic code execution.
 */
final readonly class ProposalPhpAstVerifier
{
    /** @var list<string> */
    private const array ALLOWED_FIELD_FACTORIES = ['text', 'integer', 'reference', 'compositeRef', 'orderedList'];

    /** @var list<string> */
    private const array ALLOWED_FIELD_METHODS = [
        'label',
        'requiredOnCreate',
        'notNull',
        'nullable',
        'nullableDuringTransition',
        'exposeAs',
        'hidden',
        'withImplicitExposure',
        'collation',
        'check',
        'sinceVersion',
        'unit',
        'range',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_FUNCTIONS = [
        'exec',
        'system',
        'passthru',
        'proc_open',
        'popen',
        'shell_exec',
        'assert',
        'call_user_func',
        'call_user_func_array',
        'unserialize',
        'file_put_contents',
        'unlink',
    ];

    public function __construct(
        private CompileType $compiler,
    ) {}

    /**
     * @param  array<string, string>  $existingPrefixOwners
     */
    public function verifyRoundTripCompilation(
        string $patchedPhpSource,
        int $targetVersion,
        SchemaSnapshot $previousLock,
        string $generatorVersion,
        string $selectedPrefix,
        array $existingPrefixOwners,
        string $expectedPlanDigest,
        ?string $expectedClassName = null,
    ): void {
        $reloadedType = $this->parseTypeDefinition($patchedPhpSource, $targetVersion, $expectedClassName);
        $recompiled = $this->compiler->handle(
            type: $reloadedType,
            previous: $previousLock,
            generatorVersion: $generatorVersion,
            selectedPrefix: $selectedPrefix,
            existingPrefixOwners: $existingPrefixOwners,
            inWebContext: false,
        );

        if (! hash_equals($expectedPlanDigest, $recompiled->planDigest)) {
            throw new SchemaCompileException(
                'proposal_patch_roundtrip_mismatch',
                "Recompiling patched PHP produced planDigest '{$recompiled->planDigest}' instead of expected '{$expectedPlanDigest}'.",
                [
                    'expected' => $expectedPlanDigest,
                    'actual' => $recompiled->planDigest,
                ],
            );
        }
    }

    public function parseTypeDefinition(
        string $phpSource,
        int $targetVersion,
        ?string $expectedClassName = null,
    ): TypeDefinition {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        try {
            $ast = $parser->parse($phpSource);
        } catch (PhpParserError $e) {
            throw new SchemaCompileException(
                'proposal_patch_roundtrip_mismatch',
                'Patched PHP source failed AST syntax parse: '.$e->getMessage(),
                [],
                $e,
            );
        }
        if ($ast === null) {
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Patched PHP source produced an empty AST.');
        }

        $finder = new NodeFinder;
        foreach ([Expr\Eval_::class, Expr\Include_::class, Expr\ShellExec::class] as $forbidden) {
            if ($finder->findFirstInstanceOf($ast, $forbidden) instanceof Node) {
                throw new SchemaCompileException(
                    'forbidden_ast_node',
                    'Patched PHP source contains forbidden dynamic execution node.',
                    ['node' => $forbidden],
                );
            }
        }

        foreach ($finder->findInstanceOf($ast, Expr\FuncCall::class) as $funcCall) {
            if ($funcCall->name instanceof Node\Name) {
                $fnName = strtolower($funcCall->name->getLast());
                if (in_array($fnName, self::FORBIDDEN_FUNCTIONS, true)) {
                    throw new SchemaCompileException(
                        'forbidden_ast_node',
                        "Patched PHP source contains forbidden function call '{$fnName}()'.",
                        ['function' => $fnName],
                    );
                }
            }
        }

        $classNode = $finder->findFirst(
            $ast,
            static function (Node $n) use ($expectedClassName): bool {
                if (! $n instanceof Node\Stmt\Class_) {
                    return false;
                }
                if ($expectedClassName !== null && $n->name?->toString() !== $expectedClassName) {
                    return false;
                }
                $method = $n->getMethod('describe');

                return $method instanceof ClassMethod && $method->isStatic();
            },
        );
        if (! $classNode instanceof Node\Stmt\Class_) {
            $label = $expectedClassName ?? 'TypeDefinition class';
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', "Patched PHP source did not define {$label} with static describe().");
        }

        $constants = $this->extractClassStringConstants($classNode);
        $describeMethod = $classNode->getMethod('describe');
        if (! $describeMethod instanceof ClassMethod || ! $describeMethod->isStatic() || $describeMethod->stmts === null) {
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Patched PHP source did not define static describe().');
        }

        $this->assertDescribeAllowsVersion(array_values($describeMethod->stmts), $targetVersion);

        $fields = [];
        $typeDefArgs = null;

        foreach ($describeMethod->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Expr\Assign) {
                if ($stmt->expr->var instanceof Expr\Variable && $stmt->expr->var->name === 'fields'
                    && $stmt->expr->expr instanceof Expr\Array_) {
                    foreach ($stmt->expr->expr->items as $item) {
                        $fields[] = $this->evaluateFieldExpr($item->value);
                    }

                    continue;
                }
            }

            if ($stmt instanceof Node\Stmt\If_) {
                if ($this->isVersionGuardIf($stmt)) {
                    continue;
                }
                if ($this->evaluateVersionCondition($stmt->cond, $targetVersion)) {
                    foreach ($stmt->stmts as $inner) {
                        if ($inner instanceof Node\Stmt\Expression
                            && $inner->expr instanceof Expr\Assign
                            && $inner->expr->var instanceof Expr\ArrayDimFetch
                            && $inner->expr->var->var instanceof Expr\Variable
                            && $inner->expr->var->var->name === 'fields'
                            && ! $inner->expr->var->dim instanceof Expr) {
                            $fields[] = $this->evaluateFieldExpr($inner->expr->expr);
                        } else {
                            throw new SchemaCompileException(
                                'proposal_patch_roundtrip_mismatch',
                                'Unsupported statement inside version guard in describe().',
                            );
                        }
                    }
                }

                continue;
            }

            if ($stmt instanceof Node\Stmt\Return_ && $stmt->expr instanceof Expr\New_
                && $stmt->expr->class instanceof Node\Name
                && $stmt->expr->class->getLast() === 'TypeDefinition') {
                $typeDefArgs = $this->evaluateArgs(array_values($stmt->expr->args), $constants, $targetVersion, $fields);
            }
        }

        if ($typeDefArgs === null) {
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'describe() did not return new TypeDefinition(...).');
        }

        $args = $typeDefArgs;

        return new TypeDefinition(
            typeKey: (string) ($args['typeKey'] ?? $args[0] ?? ''),
            package: (string) ($args['package'] ?? $args[1] ?? ''),
            tablePrefix: (string) ($args['tablePrefix'] ?? $args[2] ?? ''),
            primaryTable: (string) ($args['primaryTable'] ?? $args[3] ?? ''),
            schemaVersion: (int) ($args['schemaVersion'] ?? $args[4] ?? $targetVersion),
            fields: $args['fields'] ?? $args[5] ?? $fields,
            tables: $args['tables'] ?? $args[6] ?? [],
            indexes: $args['indexes'] ?? $args[7] ?? [],
            constraints: $args['constraints'] ?? $args[8] ?? [],
            views: $args['views'] ?? $args[9] ?? [],
        );
    }

    /**
     * @return array<string, string>
     */
    private function extractClassStringConstants(Node\Stmt\Class_ $classNode): array
    {
        $constants = [];
        foreach ($classNode->getConstants() as $constStmt) {
            foreach ($constStmt->consts as $const) {
                $constants[$const->name->toString()] = (string) $this->evaluateConstantExpr($const->value);
            }
        }

        return $constants;
    }

    /**
     * @param  list<Node\Stmt>  $stmts
     */
    private function assertDescribeAllowsVersion(array $stmts, int $targetVersion): void
    {
        foreach ($stmts as $stmt) {
            if (! $stmt instanceof Node\Stmt\If_) {
                continue;
            }
            if ($stmt->cond instanceof Expr\BooleanNot
                && $stmt->cond->expr instanceof Expr\FuncCall
                && $stmt->cond->expr->name instanceof Node\Name
                && $stmt->cond->expr->name->toString() === 'in_array') {
                $callArgs = $stmt->cond->expr->args;
                if (isset($callArgs[1]) && $callArgs[1] instanceof Node\Arg) {
                    $allowed = $this->evaluateConstantExpr($callArgs[1]->value);
                    if (is_array($allowed) && in_array($targetVersion, $allowed, true)) {
                        return;
                    }
                    throw new SchemaCompileException(
                        'proposal_patch_roundtrip_mismatch',
                        "Patched describe() does not allow schema version {$targetVersion}.",
                        ['targetVersion' => $targetVersion, 'allowedVersions' => $allowed],
                    );
                }
            }
        }

        throw new SchemaCompileException(
            'proposal_patch_roundtrip_mismatch',
            'Patched describe() is missing its allowed versions guard.',
        );
    }

    private function isVersionGuardIf(Node\Stmt\If_ $stmt): bool
    {
        return $stmt->cond instanceof Expr\BooleanNot
            && $stmt->cond->expr instanceof Expr\FuncCall
            && $stmt->cond->expr->name instanceof Node\Name
            && $stmt->cond->expr->name->toString() === 'in_array';
    }

    private function evaluateVersionCondition(Expr $cond, int $targetVersion): bool
    {
        if ($cond instanceof Expr\BinaryOp\GreaterOrEqual
            && $cond->left instanceof Expr\Variable
            && $cond->left->name === 'version') {
            return $targetVersion >= (int) $this->evaluateConstantExpr($cond->right);
        }

        throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Unsupported condition in describe().');
    }

    private function evaluateFieldExpr(Expr $expr): Field
    {
        $chain = [];
        $current = $expr;
        while ($current instanceof Expr\MethodCall) {
            if (! $current->name instanceof Identifier) {
                throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Dynamic method call forbidden in Field definition.');
            }
            $method = $current->name->toString();
            if (! in_array($method, self::ALLOWED_FIELD_METHODS, true)) {
                throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', "Disallowed Field method '{$method}' in patched PHP.");
            }
            $chain[] = ['method' => $method, 'args' => $this->evaluateArgs(array_values($current->args), [], 0, [])];
            $current = $current->var;
        }

        if (! $current instanceof Expr\StaticCall
            || ! $current->class instanceof Node\Name
            || $current->class->getLast() !== 'Field'
            || ! $current->name instanceof Identifier) {
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Field entry must be a Field::* static factory chain.');
        }

        $factory = $current->name->toString();
        if (! in_array($factory, self::ALLOWED_FIELD_FACTORIES, true)) {
            throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', "Disallowed Field factory '{$factory}' in patched PHP.");
        }

        $factoryArgs = $this->evaluateArgs(array_values($current->args), [], 0, []);
        $field = match ($factory) {
            'text' => Field::text(...$factoryArgs),
            'integer' => Field::integer(...$factoryArgs),
            'reference' => Field::reference(...$factoryArgs),
            'compositeRef' => Field::compositeRef(...$factoryArgs),
            'orderedList' => Field::orderedList(...$factoryArgs),
        };

        foreach (array_reverse($chain) as $call) {
            $method = $call['method'];
            $callArgs = $call['args'];
            $field = match ($method) {
                'label' => $field->label(...$callArgs),
                'requiredOnCreate' => $field->requiredOnCreate(...$callArgs),
                'notNull' => $field->notNull(),
                'nullable' => $field->nullable(...$callArgs),
                'nullableDuringTransition' => $field->nullableDuringTransition(...$callArgs),
                'exposeAs' => $field->exposeAs(...$callArgs),
                'hidden' => $field->hidden(),
                'withImplicitExposure' => $field->withImplicitExposure(...$callArgs),
                'collation' => $field->collation(...$callArgs),
                'check' => $field->check(...$callArgs),
                'sinceVersion' => $field->sinceVersion(...$callArgs),
                'unit' => $field->unit(...$callArgs),
                'range' => $field->range(...$callArgs),
            };
        }

        return $field;
    }

    /**
     * @param  list<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder>  $rawArgs
     * @param  array<string, string>  $constants
     * @param  list<Field>  $fields
     * @return array<int|string, mixed>
     */
    private function evaluateArgs(array $rawArgs, array $constants, int $version, array $fields): array
    {
        $args = [];
        foreach ($rawArgs as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Unsupported variadic/placeholder argument in patched PHP.');
            }
            $value = $this->evaluateValueExpr($arg->value, $constants, $version, $fields);
            if ($arg->name instanceof Identifier) {
                $args[$arg->name->toString()] = $value;
            } else {
                $args[] = $value;
            }
        }

        return $args;
    }

    /**
     * @param  array<string, string>  $constants
     * @param  list<Field>  $fields
     */
    private function evaluateValueExpr(Expr $expr, array $constants, int $version, array $fields): mixed
    {
        if ($expr instanceof Expr\Variable) {
            if ($expr->name === 'version') {
                return $version;
            }
            if ($expr->name === 'fields') {
                return $fields;
            }
        }

        if ($expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->class->toString() === 'self'
            && $expr->name instanceof Identifier) {
            $constName = $expr->name->toString();
            if (array_key_exists($constName, $constants)) {
                return $constants[$constName];
            }
        }

        return $this->evaluateConstantExpr($expr);
    }

    private function evaluateConstantExpr(Expr $expr): mixed
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch) {
            return match (strtolower($expr->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => throw new SchemaCompileException(
                    'proposal_patch_roundtrip_mismatch',
                    "Disallowed constant '{$expr->name->toString()}' in patched PHP.",
                ),
            };
        }
        if ($expr instanceof Expr\UnaryMinus) {
            $inner = $this->evaluateConstantExpr($expr->expr);
            if (is_int($inner) || is_float($inner)) {
                return -$inner;
            }
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            return $this->evaluateConstantExpr($expr->left).$this->evaluateConstantExpr($expr->right);
        }
        if ($expr instanceof Expr\Array_) {
            $result = [];
            foreach ($expr->items as $item) {
                if ($item->unpack) {
                    throw new SchemaCompileException('proposal_patch_roundtrip_mismatch', 'Unsupported array item in patched PHP.');
                }
                $val = $this->evaluateConstantExpr($item->value);
                if ($item->key !== null) {
                    $key = $this->evaluateConstantExpr($item->key);
                    $result[$key] = $val;
                } else {
                    $result[] = $val;
                }
            }

            return $result;
        }

        throw new SchemaCompileException(
            'proposal_patch_roundtrip_mismatch',
            'Non-literal expression ('.$expr->getType().') forbidden in patched PHP.',
        );
    }
}
