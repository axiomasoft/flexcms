<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use Closure;
use CoreX\Context\Contracts\{PhysicalBindingVerifier, ScopeAuthority, TenantContextResolver};
use FlexCMS\Sites\Context\IndependentControlStore;
use FlexCMS\Sites\Denied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator CLI, limited to Delivery's installation phase and one preselected subject. */
final readonly class VerifiedInstall
{
    private function __construct(public string $installationId, public string $subjectId) {}

    public static function run(Closure $work): mixed
    {
        $subject = getenv('SITES_INSTALLER_ID');
        if (!app()->runningInConsole() || request()->route() || !Str::isUuid($subject) || app()->bound(self::class)) {
            throw new Denied('installer');
        }
        $data = app(IndependentControlStore::class)->application(DB::connection());
        $install = new self($data['installation'], $subject);
        app()->instance(self::class, $install);
        try {
            $install->account();
            return $work($install);
        } finally {
            app()->forgetInstance(self::class);
        }
    }

    public function account(): string
    {
        if (!app()->bound(self::class) || app(self::class) !== $this) {
            throw new Denied('installer');
        }
        $tenant = app(TenantContextResolver::class)->current();
        $binding = app(ScopeAuthority::class)->resolve($tenant->account);
        if ($binding->mode !== 'open') {
            throw new Denied('closed');
        }
        app(PhysicalBindingVerifier::class)->verify($binding, $tenant, DB::connection());
        return $tenant->id();
    }
}
