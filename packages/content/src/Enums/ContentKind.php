<?php

declare(strict_types=1);

namespace FlexCMS\Content\Enums;

/**
 * Semantic content architecture kind for code-first Blueprints.
 *
 * - Single: unique page/singleton (e.g. Homepage, About)
 * - Collection: flat or date-ordered stream (e.g. Blog Posts, News, Case Studies)
 * - Structure: hierarchical tree with parent/child ordering (e.g. Docs, Categories)
 * - Taxonomy: reusable classification vocabulary (e.g. Tags, Topics, Authors)
 * - Global: site-wide settings/fragments injected into every layout (e.g. Header, Footer, Contacts)
 */
enum ContentKind: string
{
    case Single = 'single';
    case Collection = 'collection';
    case Structure = 'structure';
    case Taxonomy = 'taxonomy';
    case Global = 'global';

    public function supportsHierarchy(): bool
    {
        return $this === self::Structure || $this === self::Taxonomy;
    }

    public function isSingleton(): bool
    {
        return $this === self::Single || $this === self::Global;
    }

    public function hasRoute(): bool
    {
        return $this !== self::Global;
    }
}
