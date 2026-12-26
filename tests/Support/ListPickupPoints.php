<?php

declare(strict_types=1);

namespace Tests\Support;

use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;

final readonly class ListPickupPoints
{
    public function __construct(
        private Authorize $authorize,
        private PublishedPointFixture $source,
        private array $pageBySite,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, PointSelection $selection): PointList
    {
        // T03 controls access to the containing page. The g41 point schema is narrower than the source.
        $page = $this->pageBySite[$scope->siteId] ?? throw new Denied('hidden', 404);
        $action = $viewer->kind() === ViewerKind::Guest
            ? new ActionRequest('pages', 'read_public', ['slug', 'title'])
            : new ActionRequest('pages', 'preview', ['title'], $page);
        $decision = $this->authorize->handle($scope, $viewer, $action);
        $decision->enforce();
        if ($decision->permittedFields !== $action->fields) {
            throw new Denied;
        }

        return new PointList($this->source->read($scope, $selection->ids, ['id', 'title', 'address']));
    }
}
