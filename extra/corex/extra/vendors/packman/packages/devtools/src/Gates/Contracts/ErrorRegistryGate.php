<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Contracts;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Data\Gates\PackageManifest;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use Packman\DevTools\Scanners\Errors\ErrorSourceScanner;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Validates unique error codes, URN problem prefixes, and ProblemDefinitionProvider completeness and runtime wiring.
 */
#[Api(since: '1.0')]
final readonly class ErrorRegistryGate implements QualityGate
{
    private GateFileWalker $walker;

    public function __construct(
        private ErrorSourceScanner $scanner = new ErrorSourceScanner,
    ) {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'error-registry';
    }

    public function category(): string
    {
        return 'contracts';
    }

    public function description(): string
    {
        return 'Verifies ErrorCode wire codes, URN prefixes, and ProblemDefinitionProvider registrations.';
    }

    public function run(GateContext $context): GateResult
    {
        $targets = array_map(
            static fn (PackageManifest $package): array => ['name' => $package->name, 'path' => $package->path],
            $context->config->packages,
        );

        $report = $this->scanner->scanPackages($context->rootPath, $targets, $context->config->errorUrnPrefix());
        $diagnostics = $report->diagnostics;

        foreach ($context->config->packages as $package) {
            if ($package->devOnly) {
                continue;
            }

            foreach ($this->unwiredProviders($context->rootPath, $package) as $violation) {
                $diagnostics[] = $violation;
            }
        }

        return $diagnostics === []
            ? GateResult::pass($this->id(), $this->category(), [sprintf('Declared %d valid ErrorCode definitions across packages.', count($report->entries))])
            : GateResult::fail($this->id(), $this->category(), $diagnostics);
    }

    /** @return list<string> */
    private function unwiredProviders(string $rootPath, PackageManifest $package): array
    {
        $srcDir = rtrim($rootPath, '/').'/'.trim($package->path, '/').'/src';

        if (! is_dir($srcDir)) {
            return [];
        }

        $finder = new NodeFinder;
        /** @var array<string, string> $declared */
        $declared = [];
        /** @var array<string, true> $wired */
        $wired = [];

        foreach ($this->walker->phpFiles($srcDir) as $file) {
            $raw = $this->walker->rawContents($file);

            if ($raw === null || (! str_contains($raw, 'ProblemDefinitionProvider') && ! str_contains($raw, 'problemProviders') && ! str_contains($raw, 'ProblemDefinitions'))) {
                continue;
            }

            $resolved = $this->walker->resolvedAst($file);

            if ($resolved === null) {
                continue;
            }

            $rel = $this->walker->relativePath($rootPath, $file);
            $visitor = new class extends NodeVisitorAbstract
            {
                /** @var list<Class_> */
                public array $classes = [];

                /** @var list<Trait_> */
                public array $traits = [];

                /** @var list<StaticCall> */
                public array $registerCalls = [];

                public function enterNode(Node $node): ?int
                {
                    if ($node instanceof Class_) {
                        $this->classes[] = $node;
                    } elseif ($node instanceof Trait_) {
                        $this->traits[] = $node;
                    } elseif (
                        $node instanceof StaticCall
                        && $node->class instanceof Name
                        && $node->class->toString() === ProblemDefinitions::class
                        && $node->name instanceof Identifier
                        && $node->name->toString() === 'register'
                    ) {
                        $this->registerCalls[] = $node;
                    }

                    return null;
                }
            };

            new NodeTraverser($visitor)->traverse($resolved);

            foreach ($visitor->classes as $class) {
                if (! $class->isAbstract() && $this->implementsInterface($class->implements, ProblemDefinitionProvider::class)) {
                    $fqcn = $class->namespacedName?->toString();

                    if (is_string($fqcn)) {
                        $declared[$fqcn] = $rel;
                    }
                }

                if ($this->implementsInterface($class->implements, WithDiagnostics::class) || $class->extends !== null) {
                    $this->collectProblemProvidersMethodRefs($class->stmts, $finder, $wired);
                }
            }

            foreach ($visitor->traits as $trait) {
                $this->collectProblemProvidersMethodRefs($trait->stmts, $finder, $wired);
            }

            foreach ($visitor->registerCalls as $call) {
                $providerExpr = $this->resolveArg($call->args, 2, 'provider');

                if ($providerExpr instanceof Expr) {
                    $fqcn = $this->extractClassString($providerExpr);

                    if ($fqcn !== null) {
                        $wired[$fqcn] = true;
                    }
                }
            }
        }

        $violations = [];
        foreach ($declared as $providerFqcn => $rel) {
            if (! isset($wired[$providerFqcn])) {
                $violations[] = sprintf(
                    '[%s] ProblemDefinitionProvider %s (%s) is not wired via ProblemDefinitions::register() or WithDiagnostics::problemProviders().',
                    $package->name,
                    $providerFqcn,
                    $rel,
                );
            }
        }

        return $violations;
    }

    /**
     * @param  array<Node\Stmt>  $stmts
     * @param  array<string, true>  $wired
     */
    private function collectProblemProvidersMethodRefs(array $stmts, NodeFinder $finder, array &$wired): void
    {
        foreach ($stmts as $stmt) {
            if (! $stmt instanceof ClassMethod || $stmt->name->toString() !== 'problemProviders' || ! $stmt->isPublic() || $stmt->isAbstract() || $stmt->stmts === null) {
                continue;
            }

            /** @var list<ClassConstFetch> $fetches */
            $fetches = $finder->findInstanceOf($stmt->stmts, ClassConstFetch::class);
            foreach ($fetches as $fetch) {
                $fqcn = $this->extractClassString($fetch);

                if ($fqcn !== null) {
                    $wired[$fqcn] = true;
                }
            }

            /** @var list<String_> $strings */
            $strings = $finder->findInstanceOf($stmt->stmts, String_::class);
            foreach ($strings as $string) {
                $fqcn = ltrim($string->value, '\\');

                if ($fqcn !== '') {
                    $wired[$fqcn] = true;
                }
            }
        }
    }

    /** @param array<Name> $implements */
    private function implementsInterface(array $implements, string $targetInterface): bool
    {
        return array_any($implements, static fn (Name $name): bool => $name->toString() === $targetInterface);
    }

    /** @param array<Arg|ArgPlaceholder|VariadicPlaceholder> $args */
    private function resolveArg(array $args, int $position, string $name): ?Expr
    {
        foreach ($args as $arg) {
            if ($arg instanceof Arg && $arg->name?->toString() === $name) {
                return $arg->value;
            }
        }

        $positional = $args[$position] ?? null;

        return $positional instanceof Arg && $positional->name === null ? $positional->value : null;
    }

    private function extractClassString(Expr $expr): ?string
    {
        if (
            $expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && $expr->name instanceof Identifier
            && strtolower($expr->name->toString()) === 'class'
        ) {
            return $expr->class->toString();
        }

        if ($expr instanceof String_) {
            $fqcn = ltrim($expr->value, '\\');

            return $fqcn !== '' ? $fqcn : null;
        }

        return null;
    }
}
