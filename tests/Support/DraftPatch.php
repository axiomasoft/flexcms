<?php

declare(strict_types=1);

namespace Tests\Support;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;

final readonly class DraftPatch
{
    private function __construct(public int $version, public string $title) {}

    public static function validated(array $input, array $parameters = []): self
    {
        if ($parameters !== [] || count($input) !== 2 || ! is_int($input['version'] ?? null)
            || $input['version'] < 1 || ! is_string($input['title'] ?? null)) {
            throw new Denied('invalid_input', 422);
        }
        NodeOperation::validateTitle($input['title']);

        return new self($input['version'], $input['title']);
    }

    /** T03's seeded test node stands in for SaveDraft until T09. */
    public function apply(SiteScope $scope, Viewer $viewer, string $page): int
    {
        if ($viewer->kind() !== ViewerKind::Staff || ! app()->bound('sites.data')) {
            throw new Denied;
        }

        return app(NodeOperation::class)->edit($scope, $viewer, $page, $this->version, ['title' => $this->title]);
    }
}
