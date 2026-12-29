<?php

declare(strict_types=1);

namespace FlexStore\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $channel_id
 * @property string $cart_id
 * @property string $state
 * @property string $payment_state
 * @property string $fulfillment_state
 * @property string|null $currency
 * @property int|null $total_minor
 */
final class OrderRecord extends Model
{
    protected $table = 'cmz_orders';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'total_minor' => 'integer',
        ];
    }
}
