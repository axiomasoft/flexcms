<?php

declare(strict_types=1);

namespace FlexCMS\Tools;

use FlexCMS\Tools\Contracts\ToolCatalogue;
use FlexCMS\Tools\Contracts\ToolExecutionGuard;
use FlexCMS\Tools\Contracts\ToolInvoker;
use FlexCMS\Tools\Contracts\ToolPolicy;
use FlexCMS\Tools\Contracts\ToolSchemaValidator;
use FlexCMS\Tools\Errors\Internal\PackageProblemDefinitions;
use FlexCMS\Tools\Internal\CompiledToolCatalogue;
use FlexCMS\Tools\Internal\DenyToolPolicy;
use FlexCMS\Tools\Internal\GuardedToolInvoker;
use FlexCMS\Tools\Internal\ReadOnlyToolExecutionGuard;
use FlexCMS\Tools\Internal\ToolSchemaSupervisor;
use FlexCMS\Tools\Internal\ToolSectionCompiler;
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
