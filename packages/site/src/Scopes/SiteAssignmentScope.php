<?php

declare(strict_types=1);

namespace Flex\Site\Scopes;

use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Scopes\BaseAssignmentScope;
use Flex\Access\Data\RecordContext;
use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/** The site's persisted owner is authoritative even when a caller selects a different account. */
final class SiteAssignmentScope extends BaseAssignmentScope
{
    public const string TYPE = 'site';

    public function __construct(
        private readonly bool $tenantRequired,
        private readonly string $installationId,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return class-string<Model> */
    public function model(): string
    {
        return Site::class;
    }

    /** @return Builder<Model> */
    public function query(): Builder
    {
        $query = ($this->model())::query();

        if (! Str::isUuid($this->installationId)) {
            $query->getQuery()->whereRaw('1 = 0');

            return $query;
        }

        return $query->where($query->qualifyColumn('installation_id'), $this->installationId);
    }

    public function tenantOf(Model $record): TenantRef
    {
        if (! $record instanceof Site) {
            throw new LogicException('A site assignment must resolve to a site.');
        }

        return $this->tenantRequired ? RecordContext::tenant($record->account_id) : TenantRef::global();
    }
}
