<?php

declare(strict_types=1);

namespace Flex\Tools;

use Flex\Tools\Contracts\ToolCatalogue;
use Flex\Tools\Contracts\ToolExecutionGuard;
use Flex\Tools\Contracts\ToolInvoker;
use Flex\Tools\Contracts\ToolPolicy;
use Flex\Tools\Contracts\ToolSchemaValidator;
use Flex\Tools\Errors\Internal\PackageProblemDefinitions;
use Flex\Tools\Internal\CompiledToolCatalogue;
use Flex\Tools\Internal\DenyToolPolicy;
use Flex\Tools\Internal\GuardedToolInvoker;
use Flex\Tools\Internal\ReadOnlyToolExecutionGuard;
use Flex\Tools\Internal\ToolSchemaSupervisor;
use Flex\Tools\Internal\ToolSectionCompiler;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;

/** Explicit tool surface; no routes, migrations or auto-discovery. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ToolsServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        $this->app->tag([ToolSectionCompiler::class], ManifestSectionCompiler::class);

        $this->app->bindIf(ToolPolicy::class, DenyToolPolicy::class);
        $this->app->bindIf(ToolCatalogue::class, CompiledToolCatalogue::class);
        $this->app->bindIf(ToolSchemaValidator::class, ToolSchemaSupervisor::class);
        $this->app->bindIf(ToolExecutionGuard::class, ReadOnlyToolExecutionGuard::class);
        $this->app->bindIf(ToolInvoker::class, GuardedToolInvoker::class);
    }
}
