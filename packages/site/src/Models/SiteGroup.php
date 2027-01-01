<?php

declare(strict_types=1);

namespace Flex\Site\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $installation_id
 * @property string $group_id
 * @property string $handle
 * @property string $title
 * @property CarbonInterface $created_at
 */
final class SiteGroup extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'site_groups';

    #[\Override]
    protected $primaryKey = 'group_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'installation_id',
        'group_id',
        'handle',
        'title',
        'created_at',
    ];
}
