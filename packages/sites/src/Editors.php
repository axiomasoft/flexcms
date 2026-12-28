<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Closure;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final readonly class Editors
{
    public function __construct(private EditorialAccess $access, private RoleAdministration $roles) {}

    private function role(SiteScope $site, bool $create = false): ?string
    {
        $slug = 'site-editor-'.$site->siteId;
        $query = DB::table('aut_roles')->where('slug', $slug)->whereNull('deleted_at');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $current = $query->first(['id', 'is_system', 'assignable_to']);
        if ($current !== null && ((bool) $current->is_system || ! is_string($current->assignable_to) || json_decode($current->assignable_to, true) !== ['user'])) {
            throw new Denied('role_unavailable');
        }
        $role = $current !== null && is_string($current->id) ? $current->id : null;
        if ($role === null && $create) {
            $role = $this->roles->create($slug, 'Site editor');
            if (DB::table('aut_role_assignments')->where('role_id', $role)->exists()) {
                throw new Denied('role_unavailable');
            }
            foreach (CreateFirstAdmin::EDITOR as $action) {
                $this->roles->setScope($role, SitesModule::NODE, $action, Scope::Account);
            }
        }
        if ($role !== null && ! CreateFirstAdmin::matchesRights($role, CreateFirstAdmin::EDITOR)) {
            throw new Denied('role_unavailable');
        }

        return $role;
    }

    private function members(SiteScope $site, string $role): Builder
    {
        return DB::table('sit_users')->where($site->key()->columns())->whereNull('revoked_at')
            ->whereIn('subject_id', DB::table('aut_role_assignments')->select('principal_id')
                ->where('role_id', $role)->where('principal_type', 'user')->whereNull('workspace_id')->whereNull('expires_at'));
    }

    /** @return list<\stdClass> */
    public function index(): array
    {
        $actor = $this->access->administrator();
        if (! $this->access->canDelegate($actor)) {
            throw new Denied;
        }
        $role = $this->role($actor->scope);

        return $role !== null ? array_values($this->members($actor->scope, $role)->orderBy('login_key')->get(['subject_id', 'login_key'])->all()) : [];
    }

    /**
     * Delay reading even malformed credentials until the scoped decision under lock.
     *
     * @param  Closure(): array<string, mixed>  $credentials
     */
    public function add(Closure $credentials): void
    {
        $this->access->write(function (SiteUser $actor) use ($credentials): void {
            $input = $credentials();
            $login = $input['login_key'] ?? null;
            $password = $input['password'] ?? null;
            if (count($input) !== 2 || ! is_string($login) || ! mb_check_encoding($login, 'UTF-8')
                || trim($login) === '' || $login !== trim($login)
                || mb_strlen($login) > 191 || preg_match('/[\x00-\x1f\x7f]/', $login) === 1
                || ! is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72
                || trim($password) === '' || str_contains($password, "\0")) {
                throw new Denied('credentials', 422);
            }
            $site = $actor->scope;
            $key = $site->key()->columns();
            if (DB::table('sit_users')->where($key)->where('login_key', $login)->exists()) {
                throw new Denied('conflict', 409);
            }
            $role = $this->role($site, true);
            if ($role === null) {
                throw new Denied('role_unavailable');
            }
            $id = (string) Str::uuid();
            DB::table('sit_users')->insert($key + ['subject_id' => $id, 'login_key' => $login,
                'password_hash' => Hash::make($password)]);
            $this->roles->assign($role, app(SiteUserProvider::class)->member($site, $id, 1));
        });
    }

    public function revoke(string $subject): void
    {
        $this->access->write(function (SiteUser $actor) use ($subject): void {
            $site = $actor->scope;
            $role = $this->role($site);
            if ($role === null || ! Str::isUuid($subject) || strtolower($subject) === $actor->principalId()) {
                throw new Denied('hidden', 404);
            }
            $row = $this->members($site, $role)->where('subject_id', $subject)->lockForUpdate()->first(['subject_id', 'version']);
            if ($row === null || ! is_string($row->subject_id) || ! is_int($row->version)) {
                throw new Denied('hidden', 404);
            }
            $user = app(SiteUserProvider::class)->member($site, $row->subject_id, $row->version);
            $this->roles->unassign($role, $user);
            $changed = DB::table('sit_users')->where($site->key()->columns())->where('subject_id', $row->subject_id)
                ->where('version', $row->version)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'version' => $row->version + 1]);
            if ($changed !== 1) {
                throw new Denied('conflict', 409);
            }
        });
    }
}
