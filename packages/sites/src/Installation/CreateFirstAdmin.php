<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use AzGuard\Kernel\Identity\SubjectRef;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final class CreateFirstAdmin
{
    public function handle(VerifiedInstall $install, #[\SensitiveParameter] FirstAdminInput $input): SubjectRef
    {
        $this->subject($install, $input);
        $scope = app(ResolveSite::class)->handle(SiteInput::registered($input->key));
        // CoreX requires lifecycle activation outside a caller transaction. Runtime stays closed until ready.
        $user = app(SiteUserProvider::class)->member($scope, $install->subjectId, 1);

        return app(WorkAuthentication::class)->run($user, fn (): SubjectRef => app(SiteExecution::class)->run($scope, Viewer::authenticated($scope), function (DataScope $data) use ($user, $install): SubjectRef {
            $this->activate($install);

            // RunStep owns this transaction and admission on the Delivery path.
            return DB::transaction(fn (): SubjectRef => app(WorkScopeRunner::class)->run($data,
                fn (): SubjectRef => $this->assignRights($install, $user, self::rights())));
        })
        );
    }

    public function subject(VerifiedInstall $install, #[\SensitiveParameter] FirstAdminInput $input): void
    {
        $install->account();
        app(ResolveSite::class)->handle(SiteInput::registered($input->key));
        if (trim($input->login) === '' || mb_strlen($input->login) > 191 || $input->password === '') {
            throw new Denied('credentials');
        }

        DB::transaction(function () use ($install, $input): void {
            $key = $input->key->columns();
            DB::table('sit_sites')->where($key)->lockForUpdate()->first();
            $install->account();
            $users = DB::table('sit_users')->where('installation_id', $install->installationId);
            if (! $users->exists()) {
                DB::table('sit_users')->insert($key + ['subject_id' => $install->subjectId, 'login_key' => $input->login,
                    'password_hash' => Hash::make($input->password)]);

                return;
            }
            $row = $users->count() === 1 ? $users->where($key)->where('subject_id', $install->subjectId)
                ->where('login_key', $input->login)->whereNull('revoked_at')->where('version', 1)->first() : null;
            if ($row === null || ! is_string($row->password_hash) || ! Hash::check($input->password, $row->password_hash)) {
                throw new Denied('admin_conflict', 409);
            }
        });
    }

    public function activate(VerifiedInstall $install): void
    {
        $install->account();
        $tenant = app(TenantContextResolver::class)->current();
        if (! app(ModuleRegistry::class)->isActive(SitesModule::owner(), $tenant)) {
            app(ModuleLifecycle::class)->enable(SitesModule::owner());
        }
    }

    public const array RIGHTS = ['panel', 'install', 'disable'];

    public const array EDITOR = ['panel', 'read', 'field.title.read', 'write', 'field.title.write', 'preview'];

    /**
     * Matrix recorded by the one-shot W1 installer.
     *
     * @return list<string>
     */
    public static function rights(): array
    {
        return ResolveSite::isStore() ? [...self::RIGHTS, 'orders'] : self::RIGHTS;
    }

    /** @return list<string> */
    public static function editorialRights(): array
    {
        $rights = self::rights();
        $rights = [...$rights, ...array_values(array_diff(self::EDITOR, $rights)), 'publish', 'inbox'];

        return ResolveSite::isStore() ? [...$rights, 'catalog'] : $rights;
    }

    /** @param list<string> $rights */
    public static function matchesRights(string $role, array $rights): bool
    {
        $matrix = DB::table('aut_role_matrix')->where('role_id', $role);

        return $matrix->count() === count($rights)
            && $matrix->where('scope', 'account')->where('entity_key', SitesModule::NODE)
                ->whereNull('context_type')->whereNull('context_id')->whereIn('action', $rights)
                ->distinct()->count('action') === count($rights);
    }

    /** Delivery calls this step under RunStep's transaction and admission. */
    public function assign(VerifiedInstall $install, SiteUser $user): SubjectRef
    {
        return $this->assignRights($install, $user, self::editorialRights());
    }

    /** @param list<string> $rights */
    private function assignRights(VerifiedInstall $install, SiteUser $user, array $rights): SubjectRef
    {
        $install->account();
        $current = SiteUser::fromGuard();
        if ($user->principalId() !== $install->subjectId || ! $current instanceof SiteUser
            || $current->principalId() !== $user->principalId()
            || $current->version !== $user->version
            || ! $current->scope->equals($user->scope)) {
            throw new Denied('principal');
        }
        app(ResolveSite::class)->assertCurrent($user->scope);

        return DB::transaction(function () use ($user, $rights): SubjectRef {
            $roles = app(RoleAdministration::class);
            $role = $roles->create('administrator', 'Administrator');
            DB::table('aut_roles')->where('id', $role)->lockForUpdate()->first();
            $assignments = DB::table('aut_role_assignments')->where('role_id', $role);
            $existing = (clone $assignments)->where('principal_id', $user->principalId())
                ->where('principal_type', 'user')->whereNull('workspace_id')->whereNull('expires_at')->exists();
            if ($assignments->count() !== (int) $existing) {
                throw new Denied('role_unavailable');
            }
            if (! $existing) {
                foreach ($rights as $right) {
                    $roles->setScope($role, SitesModule::NODE, $right, Scope::Account);
                }
            }
            if (! self::matchesRights($role, $rights)) {
                throw new Denied('role_unavailable');
            }
            if (! $existing) {
                $roles->assign($role, $user);
            }

            return SubjectRef::of('user', $user->principalId());
        });
    }
}
