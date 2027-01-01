<?php

declare(strict_types=1);

namespace Flex\Site\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $installation_id
 * @property string $site_id
 * @property string $app_id
 * @property string|null $group_id
 * @property string $account_id
 * @property string $handle
 * @property string $title
 * @property string $default_locale
 * @property list<string> $enabled_locales
 * @property string|null $canonical_binding
 * @property bool $is_active
 * @property int $version
 */
final class Site extends Model
{
    #[\Override]
    protected $table = 'site_sites';

    #[\Override]
    protected $primaryKey = 'site_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'installation_id',
        'site_id',
        'app_id',
        'group_id',
        'account_id',
        'handle',
        'title',
        'default_locale',
        'enabled_locales',
        'canonical_binding',
        'is_active',
        'version',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled_locales' => 'array',
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<SiteGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(SiteGroup::class, 'group_id', 'group_id');
    }

    /** @return HasMany<SiteBinding, $this> */
    public function bindings(): HasMany
    {
        return $this->hasMany(SiteBinding::class, 'site_id', 'site_id');
    }
}
