<?php

declare(strict_types=1);

namespace Flex\Site\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $installation_id
 * @property string $binding_id
 * @property string $site_id
 * @property string $host
 * @property string $path_prefix
 * @property string|null $locale
 * @property bool $is_canonical
 * @property bool $is_active
 */
final class SiteBinding extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'site_bindings';

    #[\Override]
    protected $primaryKey = 'binding_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'installation_id',
        'binding_id',
        'site_id',
        'host',
        'path_prefix',
        'locale',
        'is_canonical',
        'is_active',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_canonical' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id', 'site_id');
    }
}
