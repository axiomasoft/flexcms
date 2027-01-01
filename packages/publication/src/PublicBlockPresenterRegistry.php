<?php

declare(strict_types=1);

namespace Flex\Publication;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PublicBlockPresenter;
use Flex\Publication\Data\PageView;
use Flex\Render\Data\BlockPresentation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Composable registry of PublicBlockPresenter implementations keyed by block
 * type or presenter name so modules register side-by-side without overwriting
 * each other's container singletons.
 */
final class PublicBlockPresenterRegistry implements PublicBlockPresenter
{
    /** @var array<string, Closure(): PublicBlockPresenter> */
    private array $byType = [];

    /** @var list<PublicBlockPresenter> */
    private array $fallbacks = [];

    /** @param Closure(): PublicBlockPresenter $presenter Resolve request services only for blocks on this page. */
    public function registerForType(string $blockType, Closure $presenter): void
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

    public function respond(ExecutionContext $site, PageView $page, Closure $next): Response
    {
        $pipeline = $next;
        foreach (array_reverse($this->activePresenters($page)) as $presenter) {
            $inner = $pipeline;
            $pipeline = static fn (): Response => $presenter->respond($site, $page, $inner);
        }

        return $pipeline();
    }

    /** @return list<BlockPresentation> */
    public function present(ExecutionContext $site, PageView $page): array
    {
        $presentations = $page->presentations;
        foreach ($this->activePresenters($page) as $presenter) {
            // The common case has at most one presenter. Copy only if the next one needs an update.
            if ($presentations !== $page->presentations) {
                $page = $page->withPresentations($presentations);
            }
            $presentations = $presenter->present($site, $page);
        }

        return $presentations;
    }

    /** @return list<PublicBlockPresenter> */
    private function activePresenters(PageView $page): array
    {
        $presenters = [];
        $seen = [];
        $types = [];

        foreach ($page->presentations as $block) {
            $type = $block->blockKey;
            if (isset($types[$type]) || ! isset($this->byType[$type])) {
                continue;
            }
            $types[$type] = true;
            $presenter = ($this->byType[$type])();
            $id = spl_object_id($presenter);
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $presenters[] = $presenter;
            }
        }

        foreach ($this->fallbacks as $presenter) {
            $id = spl_object_id($presenter);
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $presenters[] = $presenter;
            }
        }

        return $presenters;
    }
}
