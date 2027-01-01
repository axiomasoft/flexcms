<?php

declare(strict_types=1);

namespace Flex\Site\Scopes;

use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Scopes\BaseAssignmentScope;
use Flex\Access\Data\RecordContext;
use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The site's persisted owner is authoritative even when a caller selects a different account. */
final class SiteAssignmentScope extends BaseAssignmentScope
{
    public const string TYPE = 'site';

    public function __construct(private readonly bool $tenantRequired) {}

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
        return ($this->model())::query();
    }

    public function tenantOf(Model $record): TenantRef
    {
        if (! $record instanceof Site) {
            throw new LogicException('A site assignment must resolve to a site.');
        }

        return $this->tenantRequired ? RecordContext::tenant($record->account_id) : TenantRef::global();
    }
}
