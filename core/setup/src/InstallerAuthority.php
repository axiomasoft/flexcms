<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\ScopeAuthority;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use stdClass;

/** Limits installation privileges to a single CLI invocation and its live binding. */
final class InstallerAuthority
{
    private ?object $phase = null;

    public function __construct(
        private readonly Application $application,
        private readonly Request $request,
        private readonly TenantContextResolver $tenants,
        private readonly ScopeAuthority $scopes,
        private readonly PhysicalBindingVerifier $verifier,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(Closure(): string): T  $work
     * @return T
     */
    public function run(string $subject, Closure $work): mixed
    {
        InstallFailure::check($this->phase === null && $this->application->runningInConsole() && $this->request->route() === null
            && $subject !== '' && getenv('SITES_INSTALLER_ID') === $subject, 'installer');

        // Object identity prevents a captured token reviving when the same
        // process later resumes this installation for the very same subject.
        $phase = $this->phase = new stdClass;
        $account = function () use ($phase): string {
            InstallFailure::check($this->phase === $phase, 'installer');
            $tenant = $this->tenants->current();
            $binding = $this->scopes->resolve($tenant->account);
            InstallFailure::check($binding->mode === 'open', 'closed');
            $this->verifier->verify($binding, $tenant, $this->database->connection());

            return $tenant->id();
        };

        try {
            $account();

            return $work($account);
        } finally {
            $this->phase = null;
        }
    }
}
