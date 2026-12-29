<?php

declare(strict_types=1);

namespace AzGuard\Concerns\Internal;

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Authorization\Internal\ModelSubjectResolver;
use AzGuard\Authorization\Visibility;
use AzGuard\Changes\Internal\ChangePipeline;
use AzGuard\Changes\Internal\PanelManagers;
use AzGuard\Concerns\Subjects\SubjectAccess;
use AzGuard\Context\Internal\CurrentContext;
use AzGuard\Context\Internal\RequiredTenant;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\Changes\GrantManager;
use AzGuard\Contracts\Changes\PermissionManager;
use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Contracts\Roles\RoleCatalog;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Directories\PanelDirectories;
use AzGuard\Exceptions\Changes\PanelNotWritableException;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Exceptions\Changes\TenantRequiredException;
use AzGuard\Exceptions\Definitions\ConflictingPanelException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionSet;
use AzGuard\Kernel\Decision\Explanation;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Schema\Internal\SchemaBuilder;
use AzGuard\Schema\PanelSchema;
use AzGuard\Tenancy\Internal\TenantIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * The panel access of `AzGuard::panel()`: the panel, the tenant and the origin are fixed in the constructor and
 * every method works inside that partition. It forwards to the engine, the managers and the schema builder that
 * already exist and decides nothing itself.
 *
 * The tenant is the one given to `inTenant()`, otherwise the current tenant of the panel, otherwise the global tenant
 * of a panel without tenants; it is resolved at the call that needs it, never stored from the request.
 */
#[Internal]
final readonly class ScopedPanelAccess implements PanelAccess
{
    /**
     * @throws TenantMismatchException when the tenant is not of the tenant type of the panel
     */
    public function __construct(
        private Panel $panel,
        private ?TenantRef $tenant = null,
        private string $origin = IdentityCodec::DEFAULT_ORIGIN,
    ) {
        IdentityCodec::assertSourceLabel($origin);

        if ($tenant !== null && ! $tenant->isGlobal() && $tenant->type() !== $panel->tenants()->definition()?->type()) {
            throw new TenantMismatchException('Panel '.$panel->id().' does not take tenants of the type "'.$tenant->type().'".');
        }
    }

    public function definition(): Panel
    {
        return $this->panel;
    }

    public function inTenant(Model|TenantRef $tenant): self
    {
        return new self($this->panel, $tenant instanceof TenantRef ? $tenant : TenantIdentity::tenant($this->panel, $tenant), $this->origin);
    }

    public function fromOrigin(string $origin): self
    {
        return new self($this->panel, $this->tenant, $origin);
    }

    public function scope(): AccessScope
    {
        return AccessScope::in($this->requiredTenant());
    }

    public function for(Model|Authenticatable|SubjectRef $subject): SubjectAccess
    {
        if (! $subject instanceof Model && ! $subject instanceof SubjectRef) {
            $custom = $this->panel->sourceContainer()->make(ModelSubjectResolver::class)->custom($this->panel);

            if ($custom === null) {
                throw new SubjectNotAcceptedException($subject::class.' is not an Eloquent model: panel "'.$this->panel->id().'" takes models and subject references.');
            }

            $subject = $custom->resolve($subject);
        }

        return new SubjectAccess($this->panel, $subject, $this->tenant, $this->origin);
    }

    public function roles(): RoleCatalog
    {
        return PanelManagers::for($this->panel, $this->tenant ?? TenantRef::global(), $this->origin)->roles();
    }

    public function grants(): GrantManager
    {
        return $this->managers()->grants();
    }

    public function permissions(): PermissionManager
    {
        return $this->managers()->permissions();
    }

    public function schema(): PanelSchema
    {
        return $this->panel->sourceContainer()->make(SchemaBuilder::class)->for($this->panel, $this->requiredTenant());
    }

    public function decide(AccessRequest $request): Decision
    {
        return $this->panel->sourceContainer()->make(Authorizer::class)->decide($this->panel, $this->own($request));
    }

    public function decideMany(iterable $requests): DecisionSet
    {
        $own = [];
        foreach ($requests as $request) {
            $own[] = $this->own($request);
        }

        return $this->panel->sourceContainer()->make(Authorizer::class)->decideMany($own);
    }

    public function explain(AccessRequest $request): Explanation
    {
        return $this->panel->sourceContainer()->make(Authorizer::class)->explain($this->panel, $this->own($request));
    }

    public function catalog(): PermissionCatalog
    {
        return $this->panel->sourceContainer()->make(PanelRegistry::class)->catalog($this->panel->id());
    }

    public function visibility(): Visibility
    {
        return $this->panel->sourceContainer()->make(Visibility::class);
    }

    public function directories(): PanelDirectories
    {
        return new PanelDirectories($this->panel, $this->panel->sourceContainer());
    }

    public function state(): StateToken
    {
        $writer = $this->panel->writerSource();

        if (! $writer instanceof FencesReads) {
            throw new PanelNotWritableException('Panel '.$this->panel->id().' has no writer that keeps a state.');
        }

        return $writer->state($this->panel, $this->requiredTenant());
    }

    public function touch(): StateToken
    {
        return $this->panel->sourceContainer()->make(ChangePipeline::class)->touch($this->panel, 'manual');
    }

    /**
     * The request as this access may ask it: for this panel, and for the tenant of the access when it has one given.
     *
     * @throws ConflictingPanelException
     * @throws TenantMismatchException
     */
    private function own(AccessRequest $request): AccessRequest
    {
        if ($request->permission()->panel() !== $this->panel->id()) {
            throw new ConflictingPanelException('The access is for panel "'.$this->panel->id().'", the request is for "'.$request->permission()->panel().'".');
        }

        $tenant = $this->tenant ?? $this->panel->sourceContainer()->make(CurrentContext::class)->get($this->panel)?->tenant;

        if ($tenant === null) {
            return $request;
        }
        $asked = $request->tenant();

        if ($asked === null) {
            return $request->inTenant($tenant);
        }

        if (! $asked->equals($tenant)) {
            throw new TenantMismatchException('The access is for tenant "'.$tenant->key().'", the request is for "'.$asked->key().'".');
        }

        return $request;
    }

    private function managers(): PanelManagers
    {
        return PanelManagers::for($this->panel, $this->requiredTenant(), $this->origin);
    }

    /** @throws TenantRequiredException */
    private function requiredTenant(): TenantRef
    {
        return RequiredTenant::of($this->panel, $this->tenant);
    }
}
