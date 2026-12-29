<?php

declare(strict_types=1);

namespace FlexStore\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $installation_id
 * @property string $site_id
 * @property string $channel_id
 * @property string $alias
 * @property string $sellable
 * @property string $item_id
 */
final class CatalogLink extends Model
{
    protected $table = 'str_catalog_links';

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'alias';

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'installation_id',
        'site_id',
        'channel_id',
        'alias',
        'sellable',
        'item_id',
    ];
}
