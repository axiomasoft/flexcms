<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use Closure;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\ScopeAuthority;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Sites\Context\IndependentControlStore;
use FlexCMS\Sites\Denied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator CLI, limited to Delivery's installation phase and one preselected subject. */
final readonly class VerifiedInstall
{
    private function __construct(public string $installationId, public string $subjectId) {}

    /**
     * @template T
     *
     * @param  Closure(self): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $subject = getenv('SITES_INSTALLER_ID');
        if (! app()->runningInConsole() || request()->route() !== null || $subject === false || ! Str::isUuid($subject) || app()->bound(self::class)) {
            throw new Denied('installer');
        }
        $data = app(IndependentControlStore::class)->application(DB::connection());
        $installation = $data['installation'] ?? null;
        if (! is_string($installation)) {
            throw new Denied('installer');
        }
        $install = new self($installation, $subject);
        app()->instance(self::class, $install);
        try {
            $install->account();

            return $work($install);
        } finally {
            app()->forgetInstance(self::class);
        }
    }

    /** Let the physical verifier read an installing marker without issuing a CLI grant. */
    public static function closedProbe(): void
    {
        $closed = getenv('FLEXCMS_CLOSED_POOL', true);
        if (PHP_SAPI !== 'fpm-fcgi' || $closed === false || $closed === '' || app()->bound(self::class)) {
            throw new Denied('probe');
        }
        $data = app(IndependentControlStore::class)->application(DB::connection());
        $installation = $data['installation'] ?? null;
        if (! is_string($installation)) {
            throw new Denied('probe');
        }
        app()->instance(self::class, new self($installation, ''));
    }

    public function account(): string
    {
        if ($this->subjectId === '' || ! app()->bound(self::class) || app(self::class) !== $this) {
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
