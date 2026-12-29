<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Quality;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Enforces structural quality ceilings: zero eval(), zero debug dumps, zero extract(), zero inline phpstan-ignore suppressions in runtime src/.
 */
#[Api(since: '1.0')]
final readonly class QualityCeilingGuard implements QualityGate
{
    /** @var array<string, true> */
    private const array FORBIDDEN_FUNCTIONS = [
        'dd' => true,
        'dump' => true,
        'var_dump' => true,
        'extract' => true,
        'compact' => true,
    ];

    private GateFileWalker $walker;

    public function __construct(
        private int $maxFileLines = 1500,
    ) {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'quality-ceiling';
    }

    public function category(): string
    {
        return 'quality';
    }

    public function description(): string
    {
        return 'Enforces file size ceiling and blocks eval(), debug dumps, extract(), and inline @phpstan-ignore suppressions.';
    }

    public function run(GateContext $context): GateResult
    {
        $violations = [];
        $checked = 0;

        foreach ($context->config->packages as $package) {
            $srcDir = $context->packageDirectory($package).'/src';
            foreach ($this->walker->phpFiles($srcDir) as $file) {
                $checked++;
                $rel = $this->walker->relativePath($context->rootPath, $file);
                $raw = $this->walker->rawContents($file);

                if ($raw === null) {
                    continue;
                }

                $lineCount = $raw === ''
                    ? 0
                    : substr_count($raw, "\n") + (str_ends_with($raw, "\n") ? 0 : 1);

                if ($lineCount > $this->maxFileLines) {
                    $violations[] = "[{$package->name}] {$rel} has {$lineCount} lines, exceeding ceiling {$this->maxFileLines}.";
                }

                if (! $package->devOnly && str_contains($raw, '@phpstan-ignore')) {
                    $violations[] = "[{$package->name}] Inline @phpstan-ignore suppression forbidden in {$rel}.";
                }

                if (preg_match('/\b(?:eval|dd|dump|var_dump|extract|compact)\s*\(/i', $raw) !== 1) {
                    continue;
                }

                $ast = $this->walker->parseAst($file);

                if ($ast === null) {
                    continue;
                }

                $visitor = new class($package->name, $rel, self::FORBIDDEN_FUNCTIONS) extends NodeVisitorAbstract
                {
                    /** @var list<string> */
                    public array $violations = [];

                    /** @param array<string, true> $forbidden */
                    public function __construct(
                        private readonly string $packageName,
                        private readonly string $rel,
                        private readonly array $forbidden,
                    ) {}

                    public function enterNode(Node $node): ?int
                    {
                        if ($node instanceof Eval_) {
                            $this->violations[] = "[{$this->packageName}] Forbidden eval() in {$this->rel}:{$node->getStartLine()}.";
                        } elseif ($node instanceof FuncCall && $node->name instanceof Name && isset($this->forbidden[strtolower($node->name->toString())])) {
                            $this->violations[] = "[{$this->packageName}] Forbidden {$node->name->toString()}() call in {$this->rel}:{$node->getStartLine()}.";
                        }

                        return null;
                    }
                };

                new NodeTraverser($visitor)->traverse($ast);

                foreach ($visitor->violations as $violation) {
                    $violations[] = $violation;
                }
            }
        }

        return $violations === []
            ? GateResult::pass($this->id(), $this->category(), [sprintf('Verified quality ceilings across %d source files.', $checked)])
            : GateResult::fail($this->id(), $this->category(), $violations);
    }
}
