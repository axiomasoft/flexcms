<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Fields;

use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Data\Contracts\DataScopeAuthorizer;
use CoreX\Data\Contracts\FieldUsePolicy;
use CoreX\Data\Data\EntityHandle;
use CoreX\Data\Data\FieldSelection;
use CoreX\Data\Data\FieldUseRequest;
use CoreX\Data\Data\RecordRef;
use CoreX\Data\Enums\FieldUse;
use CoreX\Data\Enums\FieldUsePlanKind;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;

final class SiteFieldPolicy
{
    /** @param list<string> $fields */
    public function allow(SiteScope $scope, Viewer $viewer, Node $record, FieldUse $use, array $fields): bool
    {
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope) || ! $viewer->equals(Viewer::authenticated($scope))
            || $record->installation_id !== $scope->installationId || $record->site_id !== $scope->siteId
            || $fields !== ['title'] || ! in_array($use, [FieldUse::Read, FieldUse::Write], true)) {
            return false;
        }
        $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
        $selection = new FieldSelection($fields);
        $plan = app(FieldUsePolicy::class)->plan($data, new EntityHandle(SitesModule::NODE), new FieldUseRequest($selection, $use));
        if ($plan->kind === FieldUsePlanKind::Denied
            || ($plan->kind === FieldUsePlanKind::ScopedPredicate && ! in_array($record->id, $plan->recordIds, true))) {
            return false;
        }

        return app(DataScopeAuthorizer::class)->authorize($data, new RecordRef(SitesModule::NODE, $record->id), $selection, $use)->allowed;
    }
}
