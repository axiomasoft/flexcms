<?php

declare(strict_types=1);

namespace Flex\Forms\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $installation_id
 * @property string $site_id
 * @property string $form_id
 * @property string $sender_hash
 * @property string $operation_key
 * @property string $input_hash
 * @property array<string, mixed> $payload_json
 * @property string $status
 * @property CarbonInterface $created_at
 */
final class Submission extends Model
{
    #[\Override]
    protected $table = 'frm_submissions';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'id',
        'installation_id',
        'site_id',
        'form_id',
        'sender_hash',
        'operation_key',
        'input_hash',
        'payload_json',
        'status',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class, 'form_id');
    }
}
