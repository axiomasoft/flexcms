<?php

declare(strict_types=1);

namespace Flex\Chat\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $installation_id
 * @property string $account_id
 * @property string $site_id
 * @property string $space_key
 * @property string $chatom_space_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $status
 */
final class ChatSiteSpace extends Model
{
    #[\Override]
    protected $table = 'cht_site_spaces';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'id',
        'installation_id',
        'account_id',
        'site_id',
        'space_key',
        'chatom_space_id',
        'subject_type',
        'subject_id',
        'status',
        'created_at',
        'updated_at',
    ];
}
