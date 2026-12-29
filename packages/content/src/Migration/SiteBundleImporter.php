<?php

declare(strict_types=1);

namespace FlexCMS\Content\Migration;

use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Render\Data\BlockRegistry;

/**
 * Idempotently imports a validated `flexcms-site-bundle/1` into a ExecutionContext,
 * supporting safe `--dry-run` validation before committing drafts.
 */
final readonly class SiteBundleImporter
{
    public function __construct(
        private DocumentRepository $documents,
        private SaveDraft $saveDraft,
        private BlockRegistry $registry,
    ) {}

    /** @param array<string, mixed> $bundle */
    public function import(ExecutionContext $scope, Principal $viewer, array $bundle, bool $dryRun = false): MigrationReport
    {
        SiteBundleSchema::validate($bundle);

        $pagesImported = 0;
        $menusImported = 0;
        $sectionsImported = 0;
        $skipped = 0;
        $errors = [];

        $importGroup = function (array $entries, NodeKind $kind) use ($scope, $viewer, $dryRun, &$skipped, &$errors): int {
            $count = 0;
            foreach ($entries as $idx => $entry) {
                if (! is_array($entry) || ! is_string($entry['nodeId'] ?? null) || ! is_array($entry['body'] ?? null)) {
                    $errors[] = "Invalid {$kind->value} entry at index {$idx}.";
                    $skipped++;

                    continue;
                }
                $nodeId = $entry['nodeId'];
                $locale = is_string($entry['locale'] ?? null) && $entry['locale'] !== '' ? $entry['locale'] : $scope->locale;
                /** @var array<string, mixed> $rawBody */
                $rawBody = $entry['body'];

                try {
                    $body = match ($kind) {
                        NodeKind::Page => PageBody::fromArray($rawBody),
                        NodeKind::Menu => MenuBody::fromArray($rawBody),
                        NodeKind::Section, NodeKind::Global => SectionBody::fromArray($rawBody),
                    };

                    if (! $dryRun) {
                        $key = new DocumentKey($scope, $nodeId, $locale);
                        $existing = $this->documents->readDraft($scope, $key);
                        $expectedVersion = $existing instanceof DraftDocument ? $existing->version : 0;
                        $doc = new DraftDocument(
                            format: 1,
                            schemaVersion: 1,
                            kind: $kind,
                            key: $key,
                            version: $expectedVersion === 0 ? 1 : $expectedVersion,
                            baseRevision: $existing?->baseRevision,
                            body: $body,
                        );
                        $this->saveDraft->handle(
                            scope: $scope,
                            viewer: $viewer,
                            patch: new DraftPatch($nodeId, $locale, $expectedVersion, $this->registry->releaseId, 'bundle-import-'.$nodeId.'-'.$locale.'-'.$expectedVersion, []),
                            initialDocument: $doc,
                        );
                    }
                    $count++;
                } catch (\Throwable $e) {
                    $errors[] = "{$kind->value}:{$nodeId} ({$locale}): {$e->getMessage()}";
                    $skipped++;
                }
            }

            return $count;
        };

        $sectionsImported = $importGroup(is_array($bundle['sections'] ?? null) ? $bundle['sections'] : [], NodeKind::Section);
        $menusImported = $importGroup(is_array($bundle['menus'] ?? null) ? $bundle['menus'] : [], NodeKind::Menu);
        $pagesImported = $importGroup(is_array($bundle['pages'] ?? null) ? $bundle['pages'] : [], NodeKind::Page);

        return new MigrationReport(
            dryRun: $dryRun,
            pagesImported: $pagesImported,
            menusImported: $menusImported,
            sectionsImported: $sectionsImported,
            skipped: $skipped,
            errors: $errors,
        );
    }
}
