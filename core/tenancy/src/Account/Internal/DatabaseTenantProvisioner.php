<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Account\Internal;

use FlexCMS\Foundation\Context\Contracts\TenantDatabaseProvisioner;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\ProvisionParams;
use FlexCMS\Tenancy\Account\Internal\Jobs\CreateDatabaseFromTemplate;
use FlexCMS\Tenancy\Account\Internal\Models\Account;
use FlexCMS\Tenancy\Provisioning\Contracts\TemplateIntegrityChecks;
use Packman\Attributes\Internal;

/**
 * Persists verified provisioning parameters, then requests a committed host resource.
 * Replays require the physical owner to verify the existing account resource.
 */
#[Internal]
final readonly class DatabaseTenantProvisioner implements TenantDatabaseProvisioner
{
    public function __construct(
        private string $centralConnection,
        private TemplateIntegrityChecks $templateIntegrityVerifier,
    ) {}

    public function provision(ProvisionParams $params): void
    {
        $this->templateIntegrityVerifier->verifyCurrent(
            version: $params->templateVersion,
            clusterId: $params->clusterId,
        );

        $account = Account::on($this->centralConnection)->findOrFail($params->accountId);

        $account->forceFill([
            'cluster_id' => $params->clusterId,
            'template_version' => $params->templateVersion,
            'embedding_model' => $params->embeddingModel,
            'embedding_dim' => $params->embeddingDim,
            'vertical_code' => $params->verticalCode,
            'locale' => $params->locale,
        ])->save();

        dispatch_sync(new CreateDatabaseFromTemplate(account: new AccountRef(id: $account->id, slug: $account->slug ?? '', status: $account->status, features: [], limits: []), params: $params));
    }
}
