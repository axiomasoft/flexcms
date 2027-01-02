<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PhpParser\Token;
use SebastianBergmann\Complexity\CyclomaticComplexityCalculatingVisitor;
use SebastianBergmann\LinesOfCode\Counter;

final class SourceMetrics
{
    /** @var array<string, int> */
    public array $counts = [
        'files' => 1, 'strict' => 0, 'classes' => 0, 'interfaces' => 0, 'contracts' => 0,
        'imports' => 0, 'crossImports' => 0, 'suppressions' => 0, 'duplicates' => 0,
        'params' => 0, 'typedParams' => 0, 'returns' => 0, 'typedReturns' => 0,
        'properties' => 0, 'typedProperties' => 0, 'mixed' => 0,
        'methods' => 0, 'complexity' => 0, 'ccOver10' => 0, 'depthOver3' => 0, 'paramsOver7' => 0,
    ];

    /** @var list<string> */
    public array $imports = [];

    /** @var list<array{location: string, cc: int, depth: int, params: int, loc: int, hash: ?string}> */
    public array $methods = [];

    public function __construct(Parser $parser, string $path, string $code, ?ArchitectureReview $review = null)
    {
        $ast = $parser->parse($code) ?? throw new \RuntimeException("Cannot parse $path");
        $review?->file($path, $ast);
        $lines = substr_count($code, "\n") + (int) ($code !== '' && ! str_ends_with($code, "\n"));
        $this->counts['loc'] = $lines;
        $this->counts['logical'] = (new Counter)->countInAbstractSyntaxTree($lines, $ast)->logicalLinesOfCode();
        $tokens = $parser->getTokens();
        foreach ($tokens as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                $this->counts['suppressions'] += substr_count($token->text, '@phpstan-ignore');
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Stmt::class) as $node) {
            if ($node instanceof Stmt\Declare_) {
                foreach ($node->declares as $item) {
                    if ($item->key->toLowerString() === 'strict_types' && $item->value instanceof Node\Scalar\Int_ && $item->value->value === 1) {
                        $this->counts['strict'] = 1;
                    }
                }
            } elseif ($node instanceof Stmt\Class_) {
                $this->counts['classes']++;
            } elseif ($node instanceof Stmt\Interface_) {
                $this->counts['interfaces']++;
                $this->counts['contracts'] += (int) str_contains($path, '/Contracts/');
            } elseif ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                $prefix = $node instanceof Stmt\GroupUse ? $node->prefix->toString().'\\' : '';
                foreach ($node->uses as $use) {
                    $this->imports[] = $prefix.$use->name->toString();
                }
            } elseif ($node instanceof Stmt\Property) {
                $this->type('Properties', $node->type, count($node->props));
            } elseif ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) {
                $this->method($node, $path, $tokens, $review);
            }
        }
        $this->counts['imports'] = count($this->imports);
    }

    private function type(string $kind, ?Node $type, int $count = 1): void
    {
        $this->counts[lcfirst($kind)] += $count;
        if ($type instanceof Node) {
            $this->counts['typed'.$kind] += $count;
        }
        if ($type instanceof Node\Identifier && $type->toLowerString() === 'mixed') {
            $this->counts['mixed'] += $count;
        }
    }

    /** @param Token[] $tokens */
    private function method(Stmt\ClassMethod|Stmt\Function_ $node, string $path, array $tokens, ?ArchitectureReview $review): void
    {
        foreach ($node->params as $param) {
            $this->type('Params', $param->type);
        }
        if (! in_array($node->name->toLowerString(), ['__construct', '__destruct'], true)) {
            $this->type('Returns', $node->returnType);
        }
        $body = $node->stmts;
        if ($body === null) {
            $review?->method($path, $node);

            return;
        }

        $depth = new MethodDepth;
        $complexity = new CyclomaticComplexityCalculatingVisitor;
        (new NodeTraverser($depth, $complexity))->traverse($body);
        $cc = $complexity->cyclomaticComplexity();
        $review?->method($path, $node, $cc, $depth->maximum, $depth->calls);
        $params = count($node->params);
        $this->counts['methods']++;
        $this->counts['complexity'] += $cc;
        $this->counts['ccOver10'] += (int) ($cc > 10);
        $this->counts['depthOver3'] += (int) ($depth->maximum > 3);
        $this->counts['paramsOver7'] += (int) ($params > 7);
        $this->methods[] = [
            'location' => $path.':'.$node->getStartLine().' '.$node->name->toString(),
            'cc' => $cc, 'depth' => $depth->maximum, 'params' => $params,
            'loc' => $node->getEndLine() - $node->getStartLine() + 1,
            'hash' => self::fingerprint($body, $tokens),
        ];
    }

    /**
     * @param  Stmt[]  $stmts
     * @param  Token[]  $tokens
     */
    private static function fingerprint(array $stmts, array $tokens): ?string
    {
        if ($stmts === []) {
            return null;
        }
        $body = [];
        $end = array_last($stmts)->getEndTokenPos();
        for ($i = array_first($stmts)->getStartTokenPos(); $i <= $end; $i++) {
            if (! $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                $body[] = $tokens[$i]->text;
            }
        }

        return count($body) >= 50 ? hash('sha256', serialize($body)) : null;
    }
}
