<?php

declare(strict_types=1);

namespace Flex\Content\Models;

use AzGuard\Contracts\Scopes\MapsAssignmentScope;
use AzGuard\Contracts\Scopes\ProvidesAssignmentScope;
use AzGuard\Scopes\ContextAware;
use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $installation_id
 * @property string $site_id
 * @property string $document_id
 * @property string $handle
 * @property string $kind
 * @property string|null $blueprint_key
 * @property string|null $parent_id
 * @property int $sort_order
 * @property int $lock_version
 */
final class Document extends Model implements MapsAssignmentScope, ProvidesAssignmentScope
{
    use ContextAware;

    protected $table = 'cms_documents';

    protected $primaryKey = 'document_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'installation_id',
        'site_id',
        'document_id',
        'handle',
        'kind',
        'blueprint_key',
        'parent_id',
        'sort_order',
        'lock_version',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'lock_version' => 'integer',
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
