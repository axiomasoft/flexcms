<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Account\Laravel;

use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Tenancy\Account\Internal\Models\Account;
use FlexCMS\Tenancy\Provisioning\Data\TemplateAccountView;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** @corex-model-extension Exact Account template_version, cluster_id and db_name columns; Account remains final/private. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AccountTemplateSnapshot
{
    public static function capture(AccountRef $account, string $centralConnection): TemplateAccountView
    {
        $tenant = Account::on($centralConnection)->findOrFail($account->id);

        return new TemplateAccountView(templateVersion: $tenant->template_version, clusterId: $tenant->cluster_id, databaseName: $tenant->db_name);
    }
}
