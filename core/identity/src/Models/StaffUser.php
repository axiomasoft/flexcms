<?php

declare(strict_types=1);

namespace Flex\Identity\Models;

use AzGuard\Concerns\Subjects\HasAzGuard;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Kernel\Identity\SubjectRef;
use Carbon\CarbonInterface;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Flex\Access\Contracts\StaffPrincipal;
use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Panels\Data\PanelSession;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Staff identity model for `/admin` (DR-26). Strictly separated from storefront Customer.
 *
 * @property string $id
 * @property string $installation_id
 * @property string $email
 * @property string $name
 * @property string|null $password
 * @property string|null $mfa_secret
 * @property CarbonInterface|null $mfa_confirmed_at
 * @property bool $is_active
 * @property int $version
 * @property CarbonInterface|null $revoked_at
 */
final class StaffUser extends Authenticatable implements AzGuardSubject, FilamentUser, StaffPrincipal
{
    use HasAzGuard;

    public const string AUTH_GUARD = 'staff';

    public const string SESSION_COOKIE = PanelSession::DEFAULT_COOKIE;

    #[\Override]
    protected $table = 'users';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'id',
        'installation_id',
        'email',
        'name',
        'password',
        'mfa_secret',
        'mfa_confirmed_at',
        'is_active',
        'version',
        'revoked_at',
    ];

    /** @var list<string> */
    #[\Override]
    protected $hidden = [
        'password',
        'mfa_secret',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'version' => 'integer',
            'mfa_confirmed_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->mayAct();
    }

    public function mayAct(): bool
    {
        $attributes = $this->getAttributes();

        return ($attributes['is_active'] ?? false) === true
            && ($attributes['revoked_at'] ?? null) === null;
    }

    public function belongsToInstallation(string $installationId): bool
    {
        return $installationId !== '' && ($this->getAttributes()['installation_id'] ?? null) === $installationId;
    }

    public function principalType(): PrincipalType
    {
        return PrincipalType::User;
    }

    public function principalId(): string
    {
        return (string) $this->getKey();
    }

    public function azguardDefaultPanel(): string
    {
        return 'admin';
    }

    public function azguardRef(): SubjectRef
    {
        return PrincipalKind::Staff->subject($this->principalId());
    }
}
