<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Boundaries;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Forbids raw superglobal access, global keyword usage, and ambient env() calls inside runtime src/.
 */
#[Api(since: '1.0')]
final readonly class RuntimeGlobalsGate implements QualityGate
{
    /** @var array<string, true> */
    private const array FORBIDDEN_SUPERGLOBALS = [
        '_GET' => true,
        '_POST' => true,
        '_REQUEST' => true,
        '_COOKIE' => true,
        '_FILES' => true,
        '_SESSION' => true,
        '_ENV' => true,
        '_SERVER' => true,
        'GLOBALS' => true,
    ];

    /** @var list<string> */
    private const array DEV_HARNESS_EXEMPT = [
        '/Support/Database/',
        '/Support/Runtime/',
        '/Support/Fixtures/',
    ];

    private GateFileWalker $walker;

    public function __construct()
    {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'runtime-globals';
    }

    public function category(): string
    {
        return 'boundaries';
    }

    public function description(): string
    {
        return 'Forbids PHP superglobals, global keyword statements, and ambient env() in source files.';
    }

    public function run(GateContext $context): GateResult
    {
        $violations = [];

        foreach ($context->config->packages as $package) {
            $srcDir = $context->packageDirectory($package).'/src';
            foreach ($this->walker->phpFiles($srcDir) as $file) {
                if ($package->devOnly && $this->isDevHarnessExempt($file)) {
                    continue;
                }

                $raw = $this->walker->rawContents($file);

                if ($raw === null || preg_match('/\b(?:global\b|env\s*\()|\$(?:_GET|_POST|_REQUEST|_COOKIE|_FILES|_SESSION|_ENV|_SERVER|GLOBALS)\b/i', $raw) !== 1) {
                    continue;
                }

                $ast = $this->walker->parseAst($file);

                if ($ast === null) {
                    continue;
                }

                $rel = $this->walker->relativePath($context->rootPath, $file);
                $isLaravelCliProbe = str_contains(str_replace('\\', '/', $file), '/Laravel/');

                $visitor = new class($package->name, $rel, $isLaravelCliProbe, self::FORBIDDEN_SUPERGLOBALS) extends NodeVisitorAbstract
                {
                    /** @var list<string> */
                    public array $violations = [];

                    /** @var array<int, true> */
                    private array $exemptArgvVars = [];

                    /** @param array<string, true> $forbiddenSuperglobals */
                    public function __construct(
                        private readonly string $packageName,
                        private readonly string $rel,
                        private readonly bool $isLaravelCliProbe,
                        private readonly array $forbiddenSuperglobals,
                    ) {}

                    public function enterNode(Node $node): ?int
                    {
                        if ($node instanceof Global_) {
                            $this->violations[] = sprintf('[%s] Forbidden `global` declaration in %s:%d.', $this->packageName, $this->rel, $node->getStartLine());
                        } elseif ($node instanceof FuncCall && $node->name instanceof Name && strtolower($node->name->toString()) === 'env') {
                            $this->violations[] = sprintf('[%s] Ambient env() call in %s:%d.', $this->packageName, $this->rel, $node->getStartLine());
                        } elseif (
                            $this->isLaravelCliProbe
                            && $node instanceof ArrayDimFetch
                            && $node->var instanceof Variable
                            && $node->var->name === '_SERVER'
                            && $node->dim instanceof String_
                            && $node->dim->value === 'argv'
                        ) {
                            $this->exemptArgvVars[spl_object_id($node->var)] = true;
                        } elseif ($node instanceof Variable && is_string($node->name) && isset($this->forbiddenSuperglobals[$node->name])) {
                            if ($node->name !== '_SERVER' || ! isset($this->exemptArgvVars[spl_object_id($node)])) {
                                $this->violations[] = sprintf('[%s] Direct superglobal $%s access in %s:%d.', $this->packageName, $node->name, $this->rel, $node->getStartLine());
                            }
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
            ? GateResult::pass($this->id(), $this->category(), ['No unguarded runtime globals detected in package sources.'])
            : GateResult::fail($this->id(), $this->category(), $violations);
    }

    private function isDevHarnessExempt(string $file): bool
    {
        $normalized = str_replace('\\', '/', $file);

        return array_any(self::DEV_HARNESS_EXEMPT, fn (string $segment): bool => str_contains($normalized, $segment));
    }
}
