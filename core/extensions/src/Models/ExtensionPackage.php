<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $installation_id
 * @property string $package_id
 * @property string $version
 * @property string $digest
 * @property string $kind
 * @property string $status
 * @property string $publisher
 * @property string $renderer
 */
final class ExtensionPackage extends Model
{
    protected $table = 'ext_packages';

    protected $primaryKey = 'package_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'installation_id',
        'package_id',
        'version',
        'digest',
        'kind',
        'status',
        'publisher',
        'renderer',
    ];
}
