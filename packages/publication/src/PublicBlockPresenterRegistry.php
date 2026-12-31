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
        $current = $page;
        $presentations = $page->presentations;

        foreach ($this->activePresenters($page) as $presenter) {
            $presentations = $presenter->present($site, $current);
            $current = new PageView(
                status: $current->status,
                code: $current->code,
                headers: $current->headers,
                generation: $current->generation,
                generationLabel: $current->generationLabel,
                manifestHash: $current->manifestHash,
                nodeId: $current->nodeId,
                locale: $current->locale,
                revision: $current->revision,
                revisionLabel: $current->revisionLabel,
                owner: $current->owner,
                target: $current->target,
                location: $current->location,
                canonical: $current->canonical,
                canonicalPath: $current->canonicalPath,
                seo: $current->seo,
                menu: $current->menu,
                release: $current->release,
                theme: $current->theme,
                blocks: $current->blocks,
                entities: $current->entities,
                presentations: $presentations,
                pinnedRegistry: $current->pinnedRegistry,
                cacheKey: $current->cacheKey,
                cacheHit: $current->cacheHit,
                closedFields: $current->closedFields,
                pinnedManifestAssets: $current->pinnedManifestAssets,
            );
        }

        return $presentations;
    }

    /** @return list<PublicBlockPresenter> */
    private function activePresenters(PageView $page): array
    {
        $presenters = [];
        $seen = [];

        foreach ($page->presentations as $block) {
            $presenter = $this->byType[$block->blockKey] ?? null;
            if ($presenter === null) {
                continue;
            }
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
