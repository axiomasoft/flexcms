<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Internal Eloquent read model for `cst_pickup_points`.
 * Composite PK (installation_id, site_id, id, locale) is always enforced explicitly by PointRows.
 * Never exposed to route model binding or API responses; never call find(), save(), delete(), or refresh().
 */
final class PickupPointRow extends Model
{
    protected $table = 'cst_pickup_points';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
