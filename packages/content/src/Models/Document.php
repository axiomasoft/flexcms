<?php

declare(strict_types=1);

namespace FlexCMS\Content\Models;

use Illuminate\Database\Eloquent\Model;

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
final class Document extends Model
{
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
}
