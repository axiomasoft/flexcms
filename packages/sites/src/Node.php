<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $installation_id
 * @property string $site_id
 * @property string $slug
 * @property string $title
 * @property int $version
 */
final class Node extends Model
{
    // CoreX field decisions internally re-query by primary key.
    protected static function booted(): void
    {
        self::addGlobalScope('site', static function ($query): void {
            if (! app()->bound(SiteScope::class)) {
                throw new Denied('visibility');
            }
            $query->where(app(SiteScope::class)->key()->columns());
        });
    }

    protected $table = 'sit_nodes';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}
