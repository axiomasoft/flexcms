<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;

/**
 * Host-composed PublicationGuard verifying `extension.notice` bindings inside
 * Publication's commit transaction before `pub_heads` CAS — replacing the old
 * `FlexCMS\Extensions\PublicationHead extends GenerationRows` inheritance hack.
 */
final readonly class ExtensionPublicationGuard implements PublicationGuard
{
    public function __construct(
        private GenerationRepository $generations,
        private DocumentRepository $documents,
        private ReadGrant $grants,
        private BlockRegistry $blocks,
    ) {}

    public function assertCanAdvance(SiteScope $scope, ExpectedHead $expected, Manifest $manifest): void
    {
        if (! isset($this->blocks->blocks['extension.notice'])) {
            return;
        }

        $before = $this->generations->load($scope, $this->generations->head($scope));
        $sameBindings = $before?->activeExtensions == $manifest->activeExtensions;
        $bindings = array_values(array_filter(
            $manifest->activeExtensions,
            static fn ($entry): bool => ($entry['blockType'] ?? null) === 'extension.notice',
        ));

        foreach ($manifest->nodes as $id => $locales) {
            foreach ($locales as $locale => $number) {
                if ($sameBindings && ($before?->nodes[$id][$locale] ?? null) === $number) {
                    continue;
                }
                $key = new RevisionKey(new DocumentKey($scope, (string) $id, $locale), $number);
                $body = $this->documents->read($scope, $key)->body;
                if ($body instanceof PageBody) {
                    $this->checkSlots($scope, $body->slots, $bindings);
                }
            }
        }
    }

    /** @param array<int, object> $slots @param list<array<string, mixed>> $bindings */
    private function checkSlots(SiteScope $site, array $slots, array $bindings): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->type === 'extension.notice') {
                    $id = $placement->origin['package'] ?? null;
                    $digest = $placement->origin['digest'] ?? null;
                    $version = $bindings[0]['grantVersion'] ?? null;
                    if (
                        count($bindings) !== 1
                        || ! is_string($id)
                        || ! is_string($digest)
                        || ! is_int($version)
                        || ($bindings[0]['packageId'] ?? null) !== $id
                        || ($bindings[0]['digest'] ?? null) !== $digest
                        || ($bindings[0]['package'] ?? null) !== ReadGrant::reference($id, $digest, $version)
                        || ! $this->grants->forRender($site, $bindings[0]['package'], $version)['allowed']
                    ) {
                        throw new PublicationException('extension_unavailable', 409, 'Confirm the current notice binding.');
                    }
                }
                if ($placement->slots) {
                    $this->checkSlots($site, $placement->slots, $bindings);
                }
            }
        }
    }
}
