<?php

declare(strict_types=1);

namespace FlexCMS\Content\Migration;

use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\RevisionKey;

/**
 * Exports all pages, menus, and shared sections of a ExecutionContext into a portable,
 * deterministic `flexcms-site-bundle/1` array ready for JSON serialization.
 */
final readonly class SiteBundleExporter
{
    public function __construct(private DocumentRepository $documents) {}

    /** @return array<string, mixed> */
    public function export(ExecutionContext $scope, ?string $locale = null): array
    {
        $targetLocale = $locale ?? $scope->locale;
        $pages = [];
        foreach ($this->documents->pageKeys($scope) as $key) {
            if ($key->locale !== $targetLocale) {
                continue;
            }
            $draft = $this->documents->readDraft($scope, $key);
            $revNum = $this->documents->latestRevisionNumber($scope, $key);
            $body = $draft instanceof DraftDocument
                ? $draft->body->toArray()
                : ($revNum > 0 ? $this->documents->read($scope, new RevisionKey($key, $revNum))->body->toArray() : null);
            if ($body !== null) {
                $pages[] = ['nodeId' => $key->nodeId, 'locale' => $key->locale, 'body' => $body];
            }
        }

        $sections = [];
        foreach ($this->documents->sectionIds($scope) as $sectionId) {
            $key = new DocumentKey($scope, $sectionId, $targetLocale);
            $draft = $this->documents->readDraft($scope, $key);
            if ($draft instanceof DraftDocument) {
                $sections[] = ['nodeId' => $sectionId, 'locale' => $targetLocale, 'body' => $draft->body->toArray()];
            }
        }

        $menus = [];
        foreach (['main-menu', 'header', 'footer', 'sidebar'] as $menuId) {
            $key = new DocumentKey($scope, $menuId, $targetLocale);
            $draft = $this->documents->readDraft($scope, $key);
            if ($draft instanceof DraftDocument) {
                $menus[] = ['nodeId' => $menuId, 'locale' => $targetLocale, 'body' => $draft->body->toArray()];
            }
        }

        return [
            'schema' => SiteBundleSchema::SCHEMA,
            'exportedAt' => gmdate(DATE_ATOM),
            'siteId' => $scope->scope->scopeId,
            'locale' => $targetLocale,
            'pages' => $pages,
            'menus' => $menus,
            'sections' => $sections,
        ];
    }
}
