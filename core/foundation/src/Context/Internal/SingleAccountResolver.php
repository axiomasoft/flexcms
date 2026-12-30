<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Internal;

use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use Packman\Attributes\Internal;

/**
 * Boxed-install stub: a deterministic constant TenantContext, no config
 * lookup, no workspace. Real resolvers (host/root, flexcms/tenancy) land
 * later.
 *
 * @internal
 */
#[Internal]
final class SingleAccountResolver implements TenantContextResolver
{
    private const string ACCOUNT_ID = '00000000-0000-7000-8000-000000000000';

    private const string ACCOUNT_SLUG = 'boxed';

    private const string ACCOUNT_STATUS = 'active';

    public function current(): TenantContext
    {
        return new TenantContext(
            account: new AccountRef(
                id: self::ACCOUNT_ID,
                slug: self::ACCOUNT_SLUG,
                status: self::ACCOUNT_STATUS,
                features: [],
                limits: [],
            ),
            workspace: null,
            boxed: true,
        );
    }
}
