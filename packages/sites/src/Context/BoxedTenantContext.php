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
        $row = $this->marker->on($this->db->connection());
        if (! property_exists($row, 'account_id') || ! is_string($row->account_id)) {
            throw new \RuntimeException('sites.installation');
        }

        return new TenantContext(new AccountRef($row->account_id, 'boxed', 'active', [], []), boxed: true);
    }
}
