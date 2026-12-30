<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Audit\Laravel;

use FlexCMS\Foundation\Audit\Contracts\AuditLogger;
use FlexCMS\Foundation\Audit\Contracts\AuditRetention;
use FlexCMS\Foundation\Audit\Contracts\SynchronousAuditWriter;
use FlexCMS\Foundation\Audit\Internal\AuditObserver;
use FlexCMS\Foundation\Audit\Internal\CurrentActor;
use FlexCMS\Foundation\Audit\Internal\DatabaseSynchronousAuditWriter;
use FlexCMS\Foundation\Audit\Internal\RecordAuditEntry;
use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Context\Contracts\ImpersonationService;
use FlexCMS\Foundation\Context\Laravel\WorkQueueHandlers;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfiguredImplementation;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AuditRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->afterResolving(WorkQueueHandlers::class, static fn (WorkQueueHandlers $handlers) => $handlers->tenant(RecordAuditEntry::class));
        $app->scoped(AuditLogger::class, static fn (Application $app): AuditLogger => ConfiguredImplementation::resolve(app: $app, contract: AuditLogger::class, implementation: $app->make(CoreOptions::class)->auditLogger));
        $app->scoped(SynchronousAuditWriter::class, static fn (Application $app): SynchronousAuditWriter => new DatabaseSynchronousAuditWriter($app->make(ConnectionResolverInterface::class)));
        $app->scoped(CurrentActor::class, static fn (Application $app): CurrentActor => new CurrentActor(
            auth: $app->make(AuthFactory::class),
            impersonation: $app->make(ImpersonationService::class),
            request: static fn (): ?Request => $app->runningInConsole() || ! $app->bound('request') ? null : $app->make(Request::class),
        ));
        $app->scoped(AuditObserver::class);
        $app->singleton(AuditRetention::class, static fn (Application $app): AuditRetention => ConfiguredImplementation::resolve(app: $app, contract: AuditRetention::class, implementation: $app->make(CoreOptions::class)->auditRetention));
    }

    #[Override]
    public function boot(Application $app): void {}
}
