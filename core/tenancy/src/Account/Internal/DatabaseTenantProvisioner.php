<?php

declare(strict_types=1);

namespace Flex\Tenancy\Account\Internal;

use Flex\Foundation\Context\Contracts\TenantDatabaseProvisioner;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\ProvisionParams;
use Flex\Tenancy\Account\Internal\Jobs\CreateDatabaseFromTemplate;
use Flex\Tenancy\Account\Internal\Models\Account;
use Flex\Tenancy\Provisioning\Contracts\TemplateIntegrityChecks;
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
