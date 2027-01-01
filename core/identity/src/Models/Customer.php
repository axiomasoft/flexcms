<?php

declare(strict_types=1);

namespace Flex\Identity\Models;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Storefront customer identity model (DR-26). Strictly separated from StaffUser:
 * never implements AzGuardSubject or FilamentUser and cannot access `/admin`.
 *
 * @property string $id
 * @property string $installation_id
 * @property string $scope_type
 * @property string $scope_id
 * @property string $email
 * @property string $name
 * @property string $password
 * @property CarbonInterface|null $email_verified_at
 * @property bool $is_active
 * @property int $version
 * @property CarbonInterface|null $revoked_at
 */
final class Customer extends Authenticatable
{
    public const string AUTH_GUARD = 'customer';

    public const string SESSION_COOKIE = '__Host-customer_sid';

    #[\Override]
    protected $table = 'customers';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'id',
        'installation_id',
        'scope_type',
        'scope_id',
        'email',
        'name',
        'password',
        'email_verified_at',
        'is_active',
        'version',
        'revoked_at',
    ];

    /** @var list<string> */
    #[\Override]
    protected $hidden = [
        'password',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'version' => 'integer',
            'email_verified_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
