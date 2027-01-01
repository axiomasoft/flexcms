<?php

declare(strict_types=1);

namespace Tests\Arch;

use Flex\Content\Preview\PreviewTicketStore;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Laravel\OctaneLifecycleSubscriber;
use Flex\Foundation\Context\Laravel\WorkQueueBoundary;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Kernel\Support\BoundedCache;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Adapters\ExtensionDisplay;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Runtime\TenantSqlGuard;
use Flex\Site\Capabilities\SiteCapabilities;
use Illuminate\Contracts\Cache\Repository;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class OctaneSafetyArchTest extends TestCase
{
    /** @var list<class-string> */
    private const array CRITICAL_RESETTABLE_CLASSES = [
        ContextStateHolder::class,
        ExecutionContextTenantResolver::class,
        LocalWorkTransactions::class,
        WorkQueueBoundary::class,
        EnsureModuleActive::class,
        PanelContributionRegistry::class,
        SiteCapabilities::class,
        PersistentReleaseStore::class,
        ReleaseStore::class,
        CandidateStore::class,
        ExtensionDisplay::class,
        PreviewTicketStore::class,
        StateMachineSqlGuard::class,
        TenantSqlGuard::class,
    ];

    /**
     * Optional suggested-package singletons verified via source scan so root composer
     * does not require optional packages.
     *
     * @var list<string>
     */
    private const array OPTIONAL_RESETTABLE_FILES = [
        'core/tenancy/src/Runtime/Internal/TenantRuntimeManager.php',
    ];

    /** @var list<string> */
    private const array REQUIRED_OCTANE_EVENTS = [
        'Laravel\\Octane\\Events\\RequestReceived',
        'Laravel\\Octane\\Events\\RequestTerminated',
        'Laravel\\Octane\\Events\\TaskReceived',
        'Laravel\\Octane\\Events\\TaskTerminated',
        'Laravel\\Octane\\Events\\TickReceived',
        'Laravel\\Octane\\Events\\TickTerminated',
        'Laravel\\Octane\\Events\\OperationTerminated',
        'Laravel\\Octane\\Events\\WorkerErrorOccurred',
        'Laravel\\Octane\\Events\\WorkerStopping',
    ];

    public function test_public_page_store_cannot_accumulate_worker_state(): void
    {
        $ref = new ReflectionClass(LaravelPageCache::class);
        self::assertTrue($ref->isFinal());
        self::assertTrue($ref->isReadOnly());
        self::assertSame(['cache', 'ttlSeconds'], array_column($ref->getProperties(), 'name'));
        self::assertSame(Repository::class, (string) $ref->getProperty('cache')->getType());
        self::assertSame('int', (string) $ref->getProperty('ttlSeconds')->getType());
    }

    public function test_critical_mutable_singletons_implement_resettable(): void
    {
        foreach (self::CRITICAL_RESETTABLE_CLASSES as $class) {
            self::assertTrue(class_exists($class), "Expected class {$class} to exist.");
            $ref = new ReflectionClass($class);
            self::assertTrue(
                $ref->implementsInterface(Resettable::class),
                "Mutable singleton {$class} must implement ".Resettable::class.' for Octane/long-running worker safety.',
            );
        }

        $root = dirname(__DIR__, 2);
        foreach (self::OPTIONAL_RESETTABLE_FILES as $relPath) {
            $fullPath = $root.'/'.$relPath;
            self::assertFileExists($fullPath);
            $source = (string) file_get_contents($fullPath);
            self::assertStringContainsString('use Flex\\Kernel\\Runtime\\Resettable;', $source, "{$relPath} must import Resettable.");
            self::assertMatchesRegularExpression('/implements\s+[^{]*\bResettable\b/', $source, "{$relPath} must implement Resettable.");
        }
    }

    public function test_no_singleton_binding_injects_application_instance_directly(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = 0;

        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($it as $file) {
                    if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $base = $file->getFilename();
                    if (! str_ends_with($base, 'ServiceProvider.php') && ! str_ends_with($base, 'Registrar.php')) {
                        continue;
                    }
                    $scanned++;
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $ast = $parser->parse((string) file_get_contents($file->getPathname()));
                    if ($ast === null) {
                        continue;
                    }

                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier) {
                            continue;
                        }
                        if (! in_array($call->name->toString(), ['singleton', 'singletonIf'], true)) {
                            continue;
                        }
                        $factoryArg = $call->args[1] ?? null;
                        if (! $factoryArg instanceof Node\Arg || ! $factoryArg->value instanceof Node\Expr\Closure) {
                            continue;
                        }
                        $closure = $factoryArg->value;
                        $appVarNames = [];
                        foreach ($closure->params as $param) {
                            if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                                $typeStr = $param->type instanceof Node\Name ? strtolower($param->type->toString()) : '';
                                if (str_ends_with($typeStr, 'application') || str_ends_with($typeStr, 'container') || $param->var->name === 'app') {
                                    $appVarNames[$param->var->name] = true;
                                }
                            }
                        }
                        if ($appVarNames === []) {
                            continue;
                        }
                        foreach ($finder->findInstanceOf($closure->stmts, Node\Expr\New_::class) as $newExpr) {
                            foreach ($newExpr->args as $arg) {
                                if (! $arg instanceof Node\Arg) {
                                    continue;
                                }
                                if ($arg->value instanceof Node\Expr\Variable
                                    && is_string($arg->value->name)
                                    && isset($appVarNames[$arg->value->name])) {
                                    $className = $newExpr->class instanceof Node\Name ? $newExpr->class->toString() : '<dynamic>';
                                    $violations[] = "{$rel}:{$newExpr->getStartLine()} singleton injects \${$arg->value->name} directly into new {$className}()";
                                }
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(10, $scanned);
        self::assertSame([], $violations, 'Singleton bindings must not capture boot-time Application/Container instances inside constructors.');
    }

    public function test_no_scoped_binding_registers_into_worker_state_registry_via_after_resolving(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = 0;

        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($it as $file) {
                    if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $base = $file->getFilename();
                    if (! str_ends_with($base, 'ServiceProvider.php') && ! str_ends_with($base, 'Registrar.php')) {
                        continue;
                    }
                    $scanned++;
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $ast = $parser->parse((string) file_get_contents($file->getPathname()));
                    if ($ast === null) {
                        continue;
                    }

                    $scopedClasses = [];
                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'scoped') {
                            continue;
                        }
                        $firstArg = $call->args[0] ?? null;
                        if ($firstArg instanceof Node\Arg
                            && $firstArg->value instanceof ClassConstFetch
                            && $firstArg->value->class instanceof Node\Name
                            && $firstArg->value->name instanceof Node\Identifier
                            && $firstArg->value->name->toString() === 'class') {
                            $scopedClasses[$firstArg->value->class->getLast()] = true;
                        }
                    }

                    if ($scopedClasses === []) {
                        continue;
                    }

                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'afterResolving') {
                            continue;
                        }
                        $firstArg = $call->args[0] ?? null;
                        $secondArg = $call->args[1] ?? null;
                        if (! $firstArg instanceof Node\Arg
                            || ! $firstArg->value instanceof ClassConstFetch
                            || ! $firstArg->value->class instanceof Node\Name
                            || ! $secondArg instanceof Node\Arg
                            || ! $secondArg->value instanceof Node\Expr\Closure) {
                            continue;
                        }
                        $targetClass = $firstArg->value->class->getLast();
                        if (! isset($scopedClasses[$targetClass])) {
                            continue;
                        }
                        foreach ($finder->findInstanceOf($secondArg->value->stmts, Node\Expr\MethodCall::class) as $innerCall) {
                            if ($innerCall->name instanceof Node\Identifier && $innerCall->name->toString() === 'register') {
                                $violations[] = "{$rel}:{$innerCall->getStartLine()} scoped binding {$targetClass} must not register into WorkerStateRegistry via afterResolving";
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(10, $scanned);
        self::assertSame([], $violations, 'Scoped bindings are dropped at request end and must not be registered in singleton WorkerStateRegistry.');
    }

    public function test_octane_lifecycle_subscriber_covers_all_required_octane_events(): void
    {
        foreach (self::REQUIRED_OCTANE_EVENTS as $eventClass) {
            self::assertContains(
                $eventClass,
                OctaneLifecycleSubscriber::OCTANE_EVENTS,
                "OctaneLifecycleSubscriber must listen to {$eventClass}.",
            );
        }
    }

    public function test_octane_config_exists_and_declares_flexcms_flush_targets(): void
    {
        $configPath = dirname(__DIR__, 2).'/config/octane.php';
        self::assertFileExists($configPath);

        $config = require $configPath;
        self::assertIsArray($config);
        self::assertArrayHasKey('flush', $config);
        self::assertIsArray($config['flush']);

        self::assertSame([WorkerStateRegistry::class], $config['flush']);

        self::assertArrayHasKey('listeners', $config);
        self::assertIsArray($config['listeners']);
        $opTerminated = $config['listeners']['Laravel\\Octane\\Events\\OperationTerminated'] ?? [];
        self::assertIsArray($opTerminated);
        self::assertContains('Laravel\\Octane\\Listeners\\FlushOnce', $opTerminated);
        self::assertContains('Laravel\\Octane\\Listeners\\FlushTemporaryContainerInstances', $opTerminated);

        $reqReceived = $config['listeners']['Laravel\\Octane\\Events\\RequestReceived'] ?? [];
        self::assertIsArray($reqReceived);
        self::assertContains('Laravel\\Octane\\Listeners\\CreateConfigurationSandbox', $reqReceived);
        self::assertContains('Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToHttpKernel', $reqReceived);

        self::assertArrayHasKey('warm', $config);
        self::assertIsArray($config['warm']);
        self::assertContains('db', $config['warm']);
        self::assertContains('cache', $config['warm']);
        self::assertContains('auth', $config['warm']);
    }

    public function test_every_resettable_singleton_is_registered_in_worker_state_registry_by_a_provider(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        /** @var list<string> $resettableClasses */
        $resettableClasses = [];
        /** @var array<string, true> $scopedClasses */
        $scopedClasses = [];
        /** @var array<string, list<string>> $concreteToAbstracts */
        $concreteToAbstracts = [];
        /** @var array<string, true> $registeredAbstracts */
        $registeredAbstracts = [];

        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($it as $file) {
                    if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }

                    $ast = $parser->parse((string) file_get_contents($file->getPathname()));
                    if ($ast === null) {
                        continue;
                    }

                    $traverser = new NodeTraverser;
                    $traverser->addVisitor(new NameResolver);
                    /** @var list<Node> $resolvedAst */
                    $resolvedAst = $traverser->traverse($ast);

                    foreach ($finder->findInstanceOf($resolvedAst, Node\Stmt\Class_::class) as $classNode) {
                        if ($classNode->isAbstract() || $classNode->isAnonymous() || ! $classNode->namespacedName instanceof Node\Name) {
                            continue;
                        }
                        $fqcn = $classNode->namespacedName->toString();
                        if ($fqcn === BoundedCache::class) {
                            continue;
                        }
                        foreach ($classNode->implements as $iface) {
                            if ($iface->toString() === Resettable::class) {
                                $resettableClasses[] = $fqcn;
                                break;
                            }
                        }
                    }

                    $base = $file->getFilename();
                    if (! str_ends_with($base, 'ServiceProvider.php')
                        && ! str_ends_with($base, 'Registrar.php')
                        && ! str_ends_with($base, 'Bindings.php')) {
                        continue;
                    }

                    foreach ($finder->findInstanceOf($resolvedAst, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier) {
                            continue;
                        }
                        $method = $call->name->toString();

                        if ($method === 'scoped') {
                            $abstract = $this->classConstFqcn($call->args[0] ?? null);
                            if ($abstract !== null) {
                                $scopedClasses[$abstract] = true;
                            }

                            continue;
                        }

                        if (in_array($method, ['singleton', 'singletonIf'], true)) {
                            $abstract = $this->classConstFqcn($call->args[0] ?? null);
                            if ($abstract === null) {
                                continue;
                            }
                            $secondArg = $call->args[1] ?? null;
                            $concrete = $this->classConstFqcn($secondArg);
                            if ($concrete !== null) {
                                $concreteToAbstracts[$concrete][] = $abstract;
                            } elseif ($secondArg instanceof Node\Arg && $secondArg->value instanceof Node\Expr\Closure) {
                                foreach ($finder->findInstanceOf($secondArg->value->stmts, Node\Stmt\Return_::class) as $returnStmt) {
                                    if ($returnStmt->expr instanceof Node\Expr\New_ && $returnStmt->expr->class instanceof Node\Name) {
                                        $concreteToAbstracts[$returnStmt->expr->class->toString()][] = $abstract;
                                    }
                                }
                            }

                            continue;
                        }

                        if ($method === 'afterResolving') {
                            $abstract = $this->classConstFqcn($call->args[0] ?? null);
                            $closureArg = $call->args[1] ?? null;
                            if ($abstract === null || ! $closureArg instanceof Node\Arg || ! $closureArg->value instanceof Node\Expr\Closure) {
                                continue;
                            }
                            $usesWorkerStateRegistry = array_any($finder->findInstanceOf($closureArg->value->stmts, ClassConstFetch::class), fn (ClassConstFetch $constFetch): bool => $constFetch->class instanceof Node\Name && $constFetch->class->toString() === WorkerStateRegistry::class);
                            if (! $usesWorkerStateRegistry) {
                                continue;
                            }
                            foreach ($finder->findInstanceOf($closureArg->value->stmts, Node\Expr\MethodCall::class) as $innerCall) {
                                if ($innerCall->name instanceof Node\Identifier && $innerCall->name->toString() === 'register') {
                                    $registeredAbstracts[$abstract] = true;
                                    break;
                                }
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(15, count($resettableClasses));

        $unregistered = [];
        foreach ($resettableClasses as $class) {
            if (isset($scopedClasses[$class]) || isset($registeredAbstracts[$class])) {
                continue;
            }
            $registeredViaAbstract = false;
            foreach ($concreteToAbstracts[$class] ?? [] as $abstract) {
                if (isset($registeredAbstracts[$abstract])) {
                    $registeredViaAbstract = true;
                    break;
                }
            }
            if (! $registeredViaAbstract) {
                $unregistered[] = $class;
            }
        }

        self::assertSame([], $unregistered, 'Every non-scoped Resettable singleton must be registered in WorkerStateRegistry by its package provider.');
    }

    public function test_no_singleton_factory_captures_db_connection_or_request(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = 0;

        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($it as $file) {
                    if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $base = $file->getFilename();
                    if (! str_ends_with($base, 'ServiceProvider.php') && ! str_ends_with($base, 'Registrar.php')) {
                        continue;
                    }
                    $scanned++;
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $ast = $parser->parse((string) file_get_contents($file->getPathname()));
                    if ($ast === null) {
                        continue;
                    }

                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier
                            || ! in_array($call->name->toString(), ['singleton', 'singletonIf'], true)) {
                            continue;
                        }
                        $factoryArg = $call->args[1] ?? null;
                        if (! $factoryArg instanceof Node\Arg || ! $factoryArg->value instanceof Node\Expr\Closure) {
                            continue;
                        }
                        $stmts = $factoryArg->value->stmts;
                        foreach ($this->directMethodCalls($stmts) as $innerCall) {
                            if (! $innerCall->name instanceof Node\Identifier) {
                                continue;
                            }
                            $method = $innerCall->name->toString();
                            if ($method === 'connection') {
                                $violations[] = "{$rel}:{$innerCall->getStartLine()} singleton factory eagerly calls ->connection()";
                            }
                            if ($method === 'make') {
                                $arg = $innerCall->args[0] ?? null;
                                if (! $arg instanceof Node\Arg) {
                                    continue;
                                }
                                if ($arg->value instanceof Node\Scalar\String_ && $arg->value->value === 'request') {
                                    $violations[] = "{$rel}:{$innerCall->getStartLine()} singleton factory eagerly resolves 'request'";
                                }
                                if ($arg->value instanceof ClassConstFetch
                                    && $arg->value->class instanceof Node\Name
                                    && in_array($arg->value->class->getLast(), ['Connection', 'ConnectionInterface', 'Request'], true)) {
                                    $violations[] = "{$rel}:{$innerCall->getStartLine()} singleton factory eagerly resolves {$arg->value->class->getLast()}::class";
                                }
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(10, $scanned);
        self::assertSame([], $violations, 'Singleton factories must resolve DB connections and Request lazily rather than capturing them at first resolve.');
    }

    public function test_no_event_listener_binds_array_callable_to_singleton_or_scoped_class(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $criticalShort = array_map(
            static fn (string $fqcn): string => substr($fqcn, (int) strrpos($fqcn, '\\') + 1),
            [...self::CRITICAL_RESETTABLE_CLASSES, LaravelPageCache::class],
        );
        $violations = [];
        $scanned = 0;

        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($it as $file) {
                    if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $base = $file->getFilename();
                    if (! str_ends_with($base, 'ServiceProvider.php') && ! str_ends_with($base, 'Registrar.php')) {
                        continue;
                    }
                    $scanned++;
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $ast = $parser->parse((string) file_get_contents($file->getPathname()));
                    if ($ast === null) {
                        continue;
                    }

                    $boundShortNames = array_fill_keys($criticalShort, true);
                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier
                            || ! in_array($call->name->toString(), ['singleton', 'singletonIf', 'scoped'], true)) {
                            continue;
                        }
                        $firstArg = $call->args[0] ?? null;
                        if ($firstArg instanceof Node\Arg
                            && $firstArg->value instanceof ClassConstFetch
                            && $firstArg->value->class instanceof Node\Name) {
                            $boundShortNames[$firstArg->value->class->getLast()] = true;
                        }
                    }

                    foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                        if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'listen') {
                            continue;
                        }
                        $listenerArg = $call->args[1] ?? null;
                        if (! $listenerArg instanceof Node\Arg || ! $listenerArg->value instanceof Node\Expr\Array_) {
                            continue;
                        }
                        $firstItem = $listenerArg->value->items[0] ?? null;
                        if ($firstItem instanceof Node\ArrayItem
                            && $firstItem->value instanceof ClassConstFetch
                            && $firstItem->value->class instanceof Node\Name) {
                            $target = $firstItem->value->class->getLast();
                            if (isset($boundShortNames[$target])) {
                                $violations[] = "{$rel}:{$call->getStartLine()} ->listen() binds array callable to singleton/scoped {$target}; resolve lazily via Container::getInstance() closure instead";
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(10, $scanned);
        self::assertSame([], $violations, 'Event listeners must not use [Class, method] array callables for singleton/scoped classes under Octane.');
    }

    private function classConstFqcn(Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder|null $arg): ?string
    {
        if (! $arg instanceof Node\Arg
            || ! $arg->value instanceof ClassConstFetch
            || ! $arg->value->class instanceof Node\Name
            || ! $arg->value->name instanceof Node\Identifier
            || $arg->value->name->toString() !== 'class') {
            return null;
        }

        return $arg->value->class->toString();
    }

    /**
     * Collects method calls directly inside `$nodes` without descending into nested closures/arrow functions.
     *
     * @param  array<array-key, Node>  $nodes
     * @return list<Node\Expr\MethodCall>
     */
    private function directMethodCalls(array $nodes): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            /** @var list<Node\Expr\MethodCall> */
            public array $calls = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                if ($node instanceof Node\Expr\MethodCall) {
                    $this->calls[] = $node;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse(array_values($nodes));

        return $visitor->calls;
    }
}
