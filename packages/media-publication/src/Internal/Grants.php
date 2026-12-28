<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use FlexCMS\MediaPublication\Contracts\MediaGrantRepository;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class Grants implements MediaGrantRepository
{
    public const OWNER = 'cms.publication.image';

    public const PROFILE = 'thumbnail/gd-v1';

    public function __construct(public RestrictionJournal $journal) {}

    public function profile(): string
    {
        return self::PROFILE;
    }

    public function query(SiteScope $site, GrantRef $ref): Builder
    {
        return DB::table('mga_grants')->where($site->key()->columns())->where('locale', $site->locale)
            ->where('grant_id', $ref->id)->where('version', $ref->version);
    }

    /**
     * Resolve the file first. Every participant locks source before grant.
     *
     * @return array{stdClass, stdClass}
     */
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
        if (! $owner instanceof stdClass || ! $row instanceof stdClass || $owner->source_version !== $row->source_version) {
            throw new Denied('hidden', 404);
        }

        return [$owner, $row];
    }

    public function allowed(SiteScope $site, object $source, object $grant): void
    {
        if (! $source instanceof stdClass || ! $grant instanceof stdClass) {
            throw new Denied('integrity', 503);
        }
        if ($source->revoked_at !== null || $grant->revoked_at !== null || ($source->publish_allowed !== true && $source->publish_allowed !== 1)) {
            throw new Denied('revoked', 410);
        }
        if ($grant->released_at !== null) {
            throw app(Viewer::class)->kind() === ViewerKind::Guest
                ? new Denied('hidden', 404)
                : new Denied('released', 409);
        }
        $fileRef = is_string($source->file_ref) ? $source->file_ref : null;
        $useId = is_string($grant->use_id) ? $grant->use_id : null;
        if ($source->conversion_ref !== $grant->conversion_ref
            || $grant->profile !== self::PROFILE
            || $fileRef === null
            || ! $this->journal->permits($site, $fileRef, $useId)) {
            throw new Denied('unverified', 503);
        }
    }

    public function isPublishedGrantActive(
        SiteScope $scope,
        string $grantId,
        int $version,
        string $fileRef,
        string $useId,
        ?ConnectionInterface $connection = null,
    ): bool {
        try {
            if (! $this->journal->permits($scope, $fileRef, $useId)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $db = $connection ?? DB::connection();
        $row = $db->table('mga_grants as g')
            ->join('mga_sources as s', static function (JoinClause $join): void {
                $join->on('s.installation_id', '=', 'g.installation_id')
                    ->on('s.site_id', '=', 'g.site_id')
                    ->on('s.file_ref', '=', 'g.file_ref');
            })
            ->where('g.installation_id', $scope->installationId)
            ->where('g.site_id', $scope->siteId)
            ->where('g.grant_id', $grantId)
            ->where('g.version', $version)
            ->first([
                'g.revoked_at as g_revoked',
                'g.released_at as g_released',
                'g.source_version as g_source_version',
                'g.conversion_ref as g_conversion_ref',
                'g.profile as g_profile',
                's.revoked_at as s_revoked',
                's.publish_allowed',
                's.source_version as s_source_version',
                's.conversion_ref as s_conversion_ref',
            ]);

        if (! $row instanceof stdClass
            || $row->g_revoked !== null
            || $row->g_released !== null
            || $row->s_revoked !== null
            || ! in_array($row->publish_allowed, [true, 1], true)) {
            return false;
        }

        $gSourceVersion = is_int($row->g_source_version) || is_string($row->g_source_version) ? (int) $row->g_source_version : null;
        $sSourceVersion = is_int($row->s_source_version) || is_string($row->s_source_version) ? (int) $row->s_source_version : null;
        $gConv = is_string($row->g_conversion_ref) ? $row->g_conversion_ref : '';
        $sConv = is_string($row->s_conversion_ref) ? $row->s_conversion_ref : '';
        $gProfile = is_string($row->g_profile) ? $row->g_profile : '';

        return $gSourceVersion !== null
            && $gSourceVersion === $sSourceVersion
            && $gConv === $sConv
            && $gProfile === self::PROFILE;
    }

    public function revokeUse(
        ConnectionInterface $app,
        string $siteId,
        string $useId,
        string $changeId,
        int $position,
    ): int {
        return $app->table('mga_grants')
            ->where('site_id', $siteId)
            ->where('use_id', $useId)
            ->whereNull('revoked_at')
            ->update([
                'change_id' => $changeId,
                'journal_position' => $position,
                'revoked_at' => now(),
            ]);
    }

    public function revokeSource(
        ConnectionInterface $app,
        string $siteId,
        string $fileRef,
        string $changeId,
        int $position,
    ): int {
        return $app->table('mga_sources')
            ->where('site_id', $siteId)
            ->where('file_ref', $fileRef)
            ->whereNull('revoked_at')
            ->update([
                'change_id' => $changeId,
                'journal_position' => $position,
                'revoked_at' => now(),
                'publish_allowed' => false,
            ]);
    }
}
