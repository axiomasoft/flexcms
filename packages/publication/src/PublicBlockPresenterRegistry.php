<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Content\Documents\Placement;
use FlexCMS\Publication\Contracts\PublicBlockPresenter;
use FlexCMS\Sites\SiteScope;

/**
 * Composable registry of PublicBlockPresenter implementations keyed by block
 * type or presenter name so modules register side-by-side without overwriting
 * each other's container singletons.
 */
final class PublicBlockPresenterRegistry implements PublicBlockPresenter
{
    /** @var array<string, PublicBlockPresenter> */
    private array $byType = [];

    /** @var list<PublicBlockPresenter> */
    private array $fallbacks = [];

    public function registerForType(string $blockType, PublicBlockPresenter $presenter): void
    {
        $this->byType[$blockType] = $presenter;
    }

    public function register(PublicBlockPresenter $presenter): void
    {
        $this->fallbacks[] = $presenter;
    }

    public function hasAny(): bool
    {
        return $this->byType !== [] || $this->fallbacks !== [];
    }

    public function hasForType(string $blockType): bool
    {
        return isset($this->byType[$blockType]);
    }

    public function render(SiteScope $scope, string $pageId, Placement $placement, array $values): ?string
    {
        if (isset($this->byType[$placement->type])) {
            return $this->byType[$placement->type]->render($scope, $pageId, $placement, $values);
        }

        foreach ($this->fallbacks as $presenter) {
            $rendered = $presenter->render($scope, $pageId, $placement, $values);
            if ($rendered !== null) {
                return $rendered;
            }
        }

        return null;
    }
}
