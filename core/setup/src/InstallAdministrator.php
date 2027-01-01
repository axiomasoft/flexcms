<?php

declare(strict_types=1);

namespace Flex\Setup;

use Filament\FilamentManager;
use Filament\Panel;
use Flex\Access\Contracts\AccessChecker;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Setup\InstallFailure as Guard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Hashing\Hasher;

/** A resumed installation verifies both the existing identity and its effective panel grant. */
final readonly class InstallAdministrator
{
    public function __construct(
        private RunStep $steps,
        private Hasher $hash,
        private Factory $auth,
        private FilamentManager $filament,
        private AdminOwnerGrant $owners,
        private AccessChecker $access,
    ) {}

    public function provision(InstallPlan $plan, ?VerifiedInstall $install, string $subject): void
    {
        $intent = $plan->intent;
        $adminEmail = strtolower(is_string($intent->config['adminEmail'] ?? null) ? $intent->config['adminEmail'] : '');
        $this->steps->handle(
            $plan,
            Step::Admin,
            function () use ($install, $plan, $subject, $adminEmail, $intent): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
                StaffUser::query()->firstOrCreate(
                    ['id' => $subject],
                    [
                        'installation_id' => $plan->installation,
                        'email' => $adminEmail,
                        'name' => 'Admin',
                        'password' => $this->hash->make($intent->password),
                        'version' => 1,
                        'is_active' => true,
                    ],
                );
            },
            function () use ($plan, $adminEmail, $subject, $intent): array {
                $user = StaffUser::query()->where('id', $subject)
                    ->where('installation_id', $plan->installation)
                    ->where('version', 1)
                    ->where('email', $adminEmail)
                    ->where('revoked_at', null)
                    ->first();
                Guard::check(
                    $user instanceof StaffUser
                    && $user->revoked_at === null
                    && StaffUser::query()->getQuery()->count() === 1
                    && is_string($user->password)
                    && $this->hash->check($intent->password, $user->password),
                    'admin_conflict',
                );

                return ['subject' => $user->id, 'version' => $user->version, 'credential' => hash('sha256', $user->password)];
            },
        );

        $adminUser = StaffUser::query()->where('id', $subject)->first();
        Guard::check($adminUser instanceof StaffUser && $adminUser->mayAct(), 'admin_conflict');
        $this->auth->guard()->setUser($adminUser);
        $this->auth->guard(StaffUser::AUTH_GUARD)->setUser($adminUser);
    }

    public function grant(InstallPlan $plan, ?VerifiedInstall $install, string $subject): void
    {
        $this->steps->handle(
            $plan,
            Step::Role,
            function () use ($install, $plan, $subject): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
                $staff = StaffUser::query()->where('id', $subject)->first();
                Guard::check($staff instanceof StaffUser && $staff->mayAct(), 'role_unavailable');
                $this->owners->grantSiteOwner($staff, $plan->site);
            },
            function () use ($subject): array {
                $staff = StaffUser::query()->where('id', $subject)->first();
                $authUser = $this->auth->guard()->user();
                $panel = $this->filament->getPanel('admin');
                Guard::check(
                    $staff instanceof StaffUser
                    && $staff->is_active
                    && $staff->revoked_at === null
                    && $authUser instanceof StaffUser
                    && $authUser->id === $staff->id
                    && $panel instanceof Panel
                    && $authUser->canAccessPanel($panel)
                    && $this->access->allowed($staff, 'cms.document', 'write'),
                    'role_unavailable',
                );

                return ['subject' => $staff->id, 'rights' => ['owner']];
            },
        );
    }
}
