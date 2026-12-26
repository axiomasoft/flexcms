<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use Illuminate\Database\DatabaseManager;

final readonly class BoxedTenantContext implements TenantContextResolver
{
    public function __construct(private InstallationMarker $marker, private DatabaseManager $db) {}

    public function current(): TenantContext
    {
        $account = $this->marker->on($this->db->connection())->account_id;

        return new TenantContext(new AccountRef($account, 'boxed', 'active', [], []), boxed: true);
    }
}
