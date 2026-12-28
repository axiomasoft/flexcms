<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Auth;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final readonly class SiteUserProvider implements UserProvider
{
    public function __construct(private ResolveSite $sites, private DatabaseManager $db, private Hasher $hasher) {}

    private function scope(): SiteScope
    {
        return $this->sites->handle(SiteInput::http(request()));
    }

    private function users(SiteScope $scope): Builder
    {
        return $this->db->connection()->table('sit_users')->where($scope->key()->columns())->whereNull('revoked_at');
    }

    public function member(SiteScope $scope, string $subject, int $version): SiteUser
    {
        $this->sites->assertCurrent($scope);
        $row = Str::isUuid($subject) ? $this->users($scope)->where('subject_id', $subject)->where('version', $version)->first() : null;
        if ($row === null || ! is_string($row->subject_id) || ! is_int($row->version) || ! is_string($row->password_hash)) {
            throw new Denied('membership');
        }

        return new SiteUser($scope, $row->subject_id, $row->version, $row->password_hash);
    }

    public function retrieveById($identifier): ?SiteUser
    {
        $scope = $this->scope();
        $id = is_string($identifier) ? json_decode($identifier, true) : null;
        if (! is_array($id) || ! array_is_list($id) || count($id) !== 5 || $id[0] !== $scope->installationId
            || $id[1] !== $scope->siteId || ! is_string($id[2]) || ! is_int($id[3]) || $id[4] !== $scope->physical->restoreEpoch) {
            return null;
        }
        try {
            return $this->member($scope, $id[2], $id[3]);
        } catch (Denied) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $credentials */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?SiteUser
    {
        $scope = $this->scope();
        if (count($credentials) !== 2 || ! is_string($credentials['login_key'] ?? null) || ! is_string($credentials['password'] ?? null)) {
            return null;
        }
        $user = $this->users($scope)->where('login_key', $credentials['login_key'])->first();
        if ($user === null || ! is_string($user->subject_id) || ! is_int($user->version) || ! is_string($user->password_hash)) {
            return null;
        }

        return new SiteUser($scope, $user->subject_id, $user->version, $user->password_hash);
    }

    /** @param array<array-key, mixed> $credentials */
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        $found = $this->retrieveByCredentials($credentials);
        $password = $credentials['password'] ?? null;

        return $user instanceof SiteUser && $found instanceof SiteUser && is_string($password)
            && $found->principalId() === $user->principalId()
            && $found->version === $user->version
            && $found->scope->equals($user->scope)
            && $found->getAuthPassword() === $user->getAuthPassword()
            && $this->hasher->check($password, $user->getAuthPassword());
    }

    /** @param array<array-key, mixed> $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $user instanceof SiteUser || ! $this->validateCredentials($user, $credentials)) {
            throw new Denied('credentials');
        }
        $password = $credentials['password'] ?? null;
        if (! is_string($password)) {
            throw new Denied('credentials');
        }
        if ($force || $this->hasher->needsRehash($user->getAuthPassword())) {
            $changed = $this->users($user->scope)->where('subject_id', $user->principalId())
                ->where('version', $user->version)->where('password_hash', $user->getAuthPassword())
                ->update(['password_hash' => $this->hasher->make($password)]);
            if ($changed !== 1) {
                throw new Denied('credentials');
            }
        }
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): null
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): never
    {
        throw new Denied('remember');
    }
}
