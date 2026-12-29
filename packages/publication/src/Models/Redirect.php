<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Models;

use Illuminate\Database\Eloquent\Model;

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
final class Redirect extends Model
{
    protected $table = 'pub_redirects';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @var list<string> */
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
}
