<?php

declare(strict_types=1);

namespace Flex\Publication\Models;

use AzGuard\Contracts\Scopes\MapsAssignmentScope;
use AzGuard\Contracts\Scopes\ProvidesAssignmentScope;
use AzGuard\Scopes\ContextAware;
use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $installation_id
 * @property string $site_id
 * @property string $locale
 * @property string $source_path
 * @property string $target_path
 * @property int $status_code
 * @property bool $is_active
 */
final class Redirect extends Model implements MapsAssignmentScope, ProvidesAssignmentScope
{
    use ContextAware;

    #[\Override]
    protected $table = 'pub_redirects';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'id',
        'installation_id',
        'site_id',
        'locale',
        'source_path',
        'target_path',
        'status_code',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function azguardContextType(): string
    {
        return 'site';
    }

    public function azguardContextRelation(): string
    {
        return 'site';
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id', 'site_id');
    }
}
