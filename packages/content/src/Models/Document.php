<?php

declare(strict_types=1);

namespace Flex\Content\Models;

use AzGuard\Contracts\Scopes\MapsAssignmentScope;
use AzGuard\Contracts\Scopes\ProvidesAssignmentScope;
use AzGuard\Scopes\ContextAware;
use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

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

    #[\Override]
    protected $table = 'cms_documents';

    #[\Override]
    protected $primaryKey = 'document_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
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

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if ($field !== null || ! $query instanceof EloquentBuilder || (! is_string($value) && ! is_int($value))) {
            return parent::resolveRouteBindingQuery($query, $value, $field);
        }

        $raw = (string) $value;
        if (Str::isUuid($raw)) {
            $lower = strtolower($raw);

            return $query->where(static function (EloquentBuilder $q) use ($lower, $raw): void {
                $q->where('document_id', $lower)->orWhere('handle', $raw);
            });
        }

        return $query->where('handle', $raw);
    }
}
