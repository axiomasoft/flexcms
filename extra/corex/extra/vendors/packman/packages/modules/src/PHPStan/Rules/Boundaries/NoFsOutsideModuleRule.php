<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Boundaries;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Module filesystem operations must stay inside the module's own directory —
 * writing to external paths breaks isolation and fails across container deploys.
 *
 * Only constant paths are checked statically: absolute paths or `..` traversal
 * are rejected; dynamic paths (`storage_path(...)`, variable concatenations)
 * are ignored to avoid false positives. Scoped to module namespaces configured
 * in `parameters.packmanModules.moduleNamespaces` (core and app code are skipped).
 *
 * @implements Rule<FuncCall>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NoFsOutsideModuleRule implements Rule
{
    private const array FS_FUNCTIONS = [
        'file_put_contents', 'file_get_contents', 'fopen', 'unlink', 'mkdir', 'rmdir',
        'rename', 'copy', 'touch', 'scandir', 'opendir', 'file',
        'symlink', 'chmod', 'readfile', 'glob',
    ];

    private const array TWO_PATH_FUNCTIONS = ['copy', 'rename', 'symlink'];

    /**
     * @param  list<string>  $moduleNamespaces
     */
    public function __construct(private array $moduleNamespaces) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    /**
     * @param  FuncCall  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Name || ! $this->insideModule($scope)) {
            return [];
        }

        $function = strtolower($node->name->toString());

        if (! in_array($function, self::FS_FUNCTIONS, true)) {
            return [];
        }

        $args = $node->getArgs();

        if ($args === []) {
            return [];
        }

        $indices = in_array($function, self::TWO_PATH_FUNCTIONS, true) && isset($args[1]) ? [0, 1] : [0];
        $errors = [];

        foreach ($indices as $index) {
            $expr = $args[$index]->value;

            foreach ($this->unsafePaths($expr, $scope) as $path) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Filesystem access outside the module directory is forbidden (B-10 §7.3 enforcement): "%s".',
                    $path,
                ))
                    ->identifier('modules.fsOutsideModule')
                    ->build();
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function unsafePaths(Expr $expr, Scope $scope): array
    {
        $parts = $this->flattenConcat($expr);
        $anchored = $parts[0] instanceof Dir || $parts[0] instanceof File;
        $paths = [];

        foreach ($parts as $position => $part) {
            foreach ($scope->getType($part)->getConstantStrings() as $constantString) {
                $value = $constantString->getValue();

                if (str_contains($value, '..')) {
                    $paths[] = $value;

                    continue;
                }

                if ($position === 0 && ! $anchored && str_starts_with($value, '/')) {
                    $paths[] = $value;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return non-empty-list<Expr>
     */
    private function flattenConcat(Expr $expr): array
    {
        if (! $expr instanceof Concat) {
            return [$expr];
        }

        return [...$this->flattenConcat($expr->left), ...$this->flattenConcat($expr->right)];
    }

    private function insideModule(Scope $scope): bool
    {
        $namespace = $scope->getClassReflection()?->getName() ?? $scope->getNamespace();

        if ($namespace === null) {
            return false;
        }

        return array_any($this->moduleNamespaces, fn (string $moduleNamespace): bool => str_starts_with($namespace, rtrim($moduleNamespace, '\\').'\\'));
    }
}
