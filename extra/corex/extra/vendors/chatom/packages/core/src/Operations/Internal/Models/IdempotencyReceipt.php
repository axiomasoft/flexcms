<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Models;

use Chatom\Configuration\Data\StorageSettings;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * One durable receipt row on the space connection. Identity is the
 * composite `receipt_key`, not a surrogate id.
 *
 * @property string $space
 * @property string $actor_type
 * @property string $actor_id
 * @property string $operation
 * @property string $target_key
 * @property string $client_key
 * @property int $fingerprint_version
 * @property string $fingerprint
 * @property string $state
 * @property string|null $outcome
 * @property string|null $resource_type
 * @property string|null $resource_id
 * @property string|null $delivery_intent_id
 * @property string $retention
 * @property int $attempt
 */
#[Internal]
class IdempotencyReceipt extends Model
{
    protected $guarded = [];

    public $incrementing = false;

    protected $primaryKey = 'client_key';

    protected $hidden = ['receipt_key_hash'];

    protected $keyType = 'string';

    protected string $chatomEntity = 'receipts';

    public function getTable(): string
    {
        return $this->table ?? Container::getInstance()->make(StorageSettings::class)->table('receipts');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fingerprint_version' => 'integer',
            'attempt' => 'integer',
        ];
    }
}
