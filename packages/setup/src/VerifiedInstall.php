<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

use Closure;
use FlexCMS\Foundation\Context\Contracts\PhysicalBindingVerifier;
use FlexCMS\Foundation\Context\Contracts\ScopeAuthority;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator CLI token limited to Setup's installation phase and one preselected subject. */
final readonly class VerifiedInstall
{
    private function __construct(
        public string $installationId,
        public string $subjectId,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(self): T  $work
     * @return T
     */
    public static function run(string $installationId, Closure $work): mixed
    {
        $subject = getenv('SITES_INSTALLER_ID');
        if (! app()->runningInConsole() || request()->route() !== null || $subject === false || ! Str::isUuid($subject) || app()->bound(self::class)) {
            throw new InstallFailure('installer');
        }
        $install = new self($installationId, $subject);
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
        if ($this->subjectId === '' || ! app()->bound(self::class) || app(self::class) !== $this) {
            throw new InstallFailure('installer');
        }
        $tenant = app(TenantContextResolver::class)->current();
        $binding = app(ScopeAuthority::class)->resolve($tenant->account);
        if ($binding->mode !== 'open') {
            throw new InstallFailure('closed');
        }
        app(PhysicalBindingVerifier::class)->verify($binding, $tenant, DB::connection());

        return $tenant->id();
    }
}
