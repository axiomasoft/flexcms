<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Auth;

use CoreX\Context\Contracts\Principal;
use CoreX\Context\Enums\PrincipalType;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

final readonly class SiteUser implements Authenticatable, FilamentUser, Principal
{
    public function __construct(
        public SiteScope $scope,
        private string $subject,
        public int $version,
        private string $hash,
    ) {}

    public static function fromAuthenticatable(?Authenticatable $user): ?self
    {
        return $user instanceof self ? $user : null;
    }

    public static function fromGuard(): ?self
    {
        $guard = app(AuthFactory::class)->guard();

        return self::fromAuthenticatable($guard->user());
    }

    public function principalType(): PrincipalType
    {
        return PrincipalType::User;
    }

    public function principalId(): string
    {
        return $this->subject;
    }

    public function getAuthIdentifierName(): string
    {
        return 'subject_id';
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getAuthPassword(): string
    {
        return $this->hash;
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    public function setRememberToken($value): never
    {
        throw new Denied('remember');
    }

    public function getAuthIdentifier(): string
    {
        return json_encode([$this->scope->installationId, $this->scope->siteId, $this->subject,
            $this->version, $this->scope->physical->restoreEpoch], JSON_THROW_ON_ERROR);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && self::fromGuard() === $this
            && app(Authorize::class)->handle($this->scope, Viewer::authenticated($this->scope),
                new ActionRequest('panel', 'enter', []))->allowed;
    }
}
