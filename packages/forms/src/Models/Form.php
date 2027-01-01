<?php

declare(strict_types=1);

namespace Flex\Forms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $installation_id
 * @property string $site_id
 * @property string $handle
 * @property string $title
 * @property array<string, mixed> $schema_json
 * @property int $retention_days
 * @property array<string, mixed> $notify_config
 * @property string|null $webhook_event
 * @property bool $is_active
 * @property int $version
 */
final class Form extends Model
{
    #[\Override]
    protected $table = 'frm_forms';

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
        'handle',
        'title',
        'schema_json',
        'retention_days',
        'notify_config',
        'webhook_event',
        'is_active',
        'version',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'schema_json' => 'array',
            'notify_config' => 'array',
            'retention_days' => 'integer',
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return HasMany<Submission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class, 'form_id');
    }
}
