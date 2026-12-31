<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Models;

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
    protected $table = 'cht_site_spaces';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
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
