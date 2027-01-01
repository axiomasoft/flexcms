<?php

declare(strict_types=1);

namespace Flex\Extensions\Models;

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
    #[\Override]
    protected $table = 'ext_packages';

    #[\Override]
    protected $primaryKey = 'package_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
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
