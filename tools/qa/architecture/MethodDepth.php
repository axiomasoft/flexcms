<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

final class MethodDepth extends NodeVisitorAbstract
{
    private const array CONTROLS = [
        Stmt\If_::class, Stmt\For_::class, Stmt\Foreach_::class, Stmt\Do_::class,
        Stmt\While_::class, Stmt\Switch_::class, Stmt\TryCatch::class,
        Node\Expr\Match_::class, Node\Expr\Ternary::class,
    ];

    private int $depth = 0;

    public private(set) int $maximum = 0;

    public private(set) int $calls = 0;

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) {
            return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
        }
        if ($node instanceof Node\Expr\CallLike) {
            $this->calls++;
        }
        if (in_array($node::class, self::CONTROLS, true)) {
            $this->maximum = max($this->maximum, ++$this->depth);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if (in_array($node::class, self::CONTROLS, true)) {
            $this->depth--;
        }

        return null;
    }
}
