<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\{Denied, SiteScope, Viewer, ViewerKind};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class Grants
{
    public const OWNER = 'cms.publication.image';
    public const PROFILE = 'thumbnail/gd-v1';

    public function __construct(public RestrictionJournal $journal) {}

    public function query(SiteScope $site, GrantRef $ref): Builder
    {
        return DB::table('mga_grants')->where($site->key()->columns())->where('locale', $site->locale)
            ->where('grant_id', $ref->id)->where('version', $ref->version);
    }

    /** Resolve the file first. Every participant locks source before grant. */
    public function pair(SiteScope $site, GrantRef $ref, ?bool $exclusive = null): array
    {
        $query = $this->query($site, $ref);
        $file = (clone $query)->value('file_ref') ?? throw new Denied('hidden', 404);
        $source = DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $file);
        if ($exclusive !== null) {
            $source->lock($exclusive);
            $query->lock($exclusive);
        }
        $owner = $source->first();
        $row = $query->where('file_ref', $file)->first();
        if (!$owner || !$row || $owner->source_version !== $row->source_version) {
            throw new Denied('hidden', 404);
        }
        return [$owner, $row];
    }

    public function allowed(SiteScope $site, object $source, object $grant): void
    {
        if ($source->revoked_at || $grant->revoked_at || !$source->publish_allowed) {
            throw new Denied('revoked', 410);
        }
        if ($grant->released_at) {
            throw app(Viewer::class)->kind() === ViewerKind::Guest
                ? new Denied('hidden', 404)
                : new Denied('released', 409);
        }
        if ($source->conversion_ref !== $grant->conversion_ref || $grant->profile !== self::PROFILE
            || !$this->journal->permits($site, $source->file_ref, $grant->use_id)) {
            throw new Denied('unverified', 503);
        }
    }
}
