<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Optional detail for comparing two snapshots parsed by the same tool. */
final class ArchitectureReview
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [
        'methods' => [], 'calls' => [], 'publicFields' => [], 'wideCalls' => [],
        'imports' => [], 'requires' => [], 'duplicates' => [],
        'suppressions' => [], 'excludePaths' => [], 'ignoreErrors' => [],
    ];

    /** @var array<int, string> */
    private array $owners = [];

    /** @param Stmt[] $ast */
    public function file(string $path, array $ast): void
    {
        $this->owners = [];
        $anonymous = 0;
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($ast, Stmt\ClassLike::class) as $class) {
            $owner = $path.' '.($class->name?->toString() ?? 'anonymous#'.++$anonymous);
            $width = 0;
            foreach ($class->getProperties() as $property) {
                if ($property->isPublic() && ! $property->isStatic()) {
                    $width += count($property->props);
                }
            }
            foreach ($class->getMethods() as $method) {
                $this->owners[spl_object_id($method)] = $owner.'::';
                foreach ($method->params as $param) {
                    $width += (int) $param->isPublic();
                }
            }
            if ($width > 0) {
                $this->rows['publicFields'][$owner] = $width;
            }
        }

        $calls = $finder->findInstanceOf($ast, Expr\CallLike::class);
        $this->rows['calls'][$path] = count($calls);
        $this->wideCalls($path, $calls);
    }

    /** @param Expr\CallLike[] $calls */
    private function wideCalls(string $path, array $calls): void
    {
        $occurrences = [];
        foreach ($calls as $call) {
            $args = $call->getRawArgs();
            if (count($args) <= 7) {
                continue;
            }
            $name = match (true) {
                $call instanceof Expr\New_ => $call->class,
                $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall,
                $call instanceof Expr\StaticCall, $call instanceof Expr\FuncCall => $call->name,
                default => null,
            };
            $target = $name instanceof Node\Identifier || $name instanceof Node\Name ? $name->toString() : '(dynamic)';
            $occurrences[$target] = ($occurrences[$target] ?? 0) + 1;
            $named = $forwarded = 0;
            foreach ($args as $arg) {
                if (! $arg instanceof Node\Arg || ! $arg->name instanceof Node\Identifier) {
                    continue;
                }
                $named++;
                $value = $arg->value;
                if (($value instanceof Expr\Variable && $value->name === $arg->name->toString())
                    || ($value instanceof Expr\PropertyFetch && $value->name instanceof Node\Identifier && $value->name->toString() === $arg->name->toString())) {
                    $forwarded++;
                }
            }
            $this->rows['wideCalls'][$path.' '.$target.'#'.$occurrences[$target]] = [
                'args' => count($args), 'named' => $named, 'forwarded' => $forwarded,
            ];
        }
    }

    public function method(string $path, Stmt\ClassMethod|Stmt\Function_ $node, int $cc = 0, int $depth = 0): void
    {
        $id = ($this->owners[spl_object_id($node)] ?? $path.' ').$node->name->toString();
        if (isset($this->rows['methods'][$id])) {
            throw new \RuntimeException("Ambiguous method in review: $id");
        }
        $nullable = $bool = $promoted = 0;
        foreach ($node->params as $param) {
            $promoted += (int) $param->isPublic();
            $type = $param->type;
            $nullable += (int) ($type instanceof Node\NullableType);
            $types = $type instanceof Node\UnionType ? $type->types : [$type instanceof Node\NullableType ? $type->type : $type];
            foreach ($types as $member) {
                if ($member instanceof Node\Identifier) {
                    $nullable += (int) ($member->toLowerString() === 'null');
                    $bool += (int) ($member->toLowerString() === 'bool');
                }
            }
        }
        $this->rows['methods'][$id] = [
            'kind' => $node->name->toLowerString() === '__construct' ? ($promoted > 0 ? 'record' : 'constructor') : 'routine',
            'public' => $node instanceof Stmt\Function_ || $node->isPublic(),
            'calls' => count((new NodeFinder)->findInstanceOf($node->stmts ?? [], Expr\CallLike::class)),
            'cc' => $cc, 'depth' => $depth, 'params' => count($node->params),
            'nullable' => $nullable, 'bool' => $bool,
            'loc' => $node->getEndLine() - $node->getStartLine() + 1,
        ];
    }

    /** @param array<string, array<string, int>> $edges */
    public function dependencies(string $section, array $edges): void
    {
        foreach ($edges as $from => $targets) {
            foreach ($targets as $to => $count) {
                $this->rows[$section][$from.' -> '.$to] = $count;
            }
        }
    }

    /**
     * PHPStan's flat shortcut excludes both analysis and symbol discovery.
     *
     * @param  array<mixed>  $paths
     * @return list<string>
     */
    public static function excludedPaths(array $paths): array
    {
        $groups = array_is_list($paths) ? ['analyseAndScan' => $paths] : $paths;
        $rules = [];
        foreach ($groups as $mode => $patterns) {
            foreach ($patterns as $pattern) {
                $rules[] = $mode.' '.$pattern;
            }
        }

        return $rules;
    }

    /** @param array<mixed> $rules */
    public function exclusions(string $section, array $rules): void
    {
        if ($section === 'excludePaths') {
            $rules = self::excludedPaths($rules);
        }
        foreach ($rules as $rule) {
            $key = is_string($rule) ? $rule : json_encode($rule, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->rows[$section][$key] = true;
        }
    }

    /**
     * @param  array<mixed>  $previous
     * @param  array<mixed>  $current
     * @return array<string, array<array-key, array{before: mixed, after: mixed}>>
     */
    public static function changes(array $previous, array $current): array
    {
        $changes = [];
        foreach ((new self)->rows as $section => $_) {
            $old = $previous['review'][$section] ?? null;
            $new = $current['review'][$section] ?? null;
            if (! is_array($old) || ! is_array($new)) {
                throw new \InvalidArgumentException('Both snapshots must be collected with --review');
            }
            foreach (array_keys($old + $new) as $id) {
                $before = $old[$id] ?? null;
                $after = $new[$id] ?? null;
                if ($before !== $after) {
                    $changes[$section][$id] = ['before' => $before, 'after' => $after];
                }
            }
        }

        return $changes;
    }
}
