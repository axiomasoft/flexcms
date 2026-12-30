<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;

/** Reads the site's section documents; never accepts browser-supplied section values. */
final readonly class SharedSections
{
    public function __construct(private DocumentRows $rows, private ContentAuthorizer $authorizer) {}

    /** @return array<string, array<string, mixed>> */
    public function all(ExecutionContext $scope, Principal $viewer, string $locale): array
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'read');
        $sections = [];
        foreach ($this->rows->sectionIds($scope) as $id) {
            $key = new DocumentKey($scope, $id, $locale);
            if ($this->rows->latestRevisionNumber($scope, $key) === 0 && ! $this->rows->readDraft($scope, $key) instanceof DraftDocument) {
                continue;
            }
            $this->load($scope, $viewer, $locale, $id, $sections, []);
        }

        return $sections;
    }

    /** @return array<string, array<string, mixed>> */
    public function require(ExecutionContext $scope, Principal $viewer, string $locale, string $id, bool $forWrite = false, bool $activeDrafts = false): array
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'read', $id);
        $sections = [];
        $this->load($scope, $viewer, $locale, $id, $sections, [], $forWrite, $activeDrafts);

        return $sections;
    }

    /**
     * @param  array<string, array<string, mixed>>  $sections
     * @param  list<string>  $stack
     */
    private function load(ExecutionContext $scope, Principal $viewer, string $locale, string $id, array &$sections, array $stack, bool $forWrite = false, bool $activeDrafts = false): void
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'read', $id);
        if (in_array($id, $stack, true)) {
            throw new ContentException('section_cycle', 422, 'Recursive shared section.');
        }
        if (isset($sections[$id])) {
            return;
        }
        $node = $forWrite ? $this->rows->lockNode($scope, $id) : $this->rows->findNode($scope, $id);
        if ($node === null || $node['kind'] !== NodeKind::Section) {
            throw new ContentException('unknown_section', 422, 'Section is unavailable in this site.');
        }
        $key = new DocumentKey($scope, $id, $locale);
        $revision = $this->rows->latestRevisionNumber($scope, $key);
        // Write-graph checks follow active drafts. Display/detach retain revision semantics.
        $draft = $forWrite
            ? ($this->rows->lockDraft($scope, $key)['document'] ?? null)
            : $this->rows->readDraft($scope, $key);
        $usesDraft = $draft !== null && ($activeDrafts || $revision === 0);
        $document = $usesDraft ? $draft : ($revision > 0 ? $this->rows->read($scope, new RevisionKey($key, $revision)) : null);
        if (! $document?->body instanceof SectionBody) {
            throw new ContentException('unknown_section', 422, 'Section has no document in this language.');
        }
        $values = $document->body->values;
        if (isset($values['preset'])) {
            $parent = $values['preset'];
            if (! is_string($parent)) {
                throw new ContentException('invalid_preset', 422, 'Invalid section reference.');
            }
            $this->load($scope, $viewer, $locale, $parent, $sections, [...$stack, $id], $forWrite, $activeDrafts);
            $values = array_replace($sections[$parent]['values'], $values);
        }
        $sections[$id] = ['version' => $usesDraft ? 'd'.$document->version : 'w'.$revision, 'values' => $values];
    }
}
