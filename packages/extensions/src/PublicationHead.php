<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Content\Documents\{DocumentKey, PageBody, RevisionKey};
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\Data\{ExpectedHead, Manifest};
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Sites\SiteScope;

/** Check the pinned notice in T11's existing publish transaction, before its head CAS. */
final class PublicationHead extends GenerationRows
{
    public function advance(SiteScope $scope, ExpectedHead $expected, Manifest $manifest): bool
    {
        $before = $this->load($scope, $this->head($scope));
        $sameBindings = $before?->activeExtensions == $manifest->activeExtensions;
        $bindings = array_values(array_filter($manifest->activeExtensions,
            static fn ($entry) => ($entry['blockType'] ?? null) === 'extension.notice'));
        foreach ($manifest->nodes as $id => $locales) {
            foreach ($locales as $locale => $number) {
                if ($sameBindings && ($before->nodes[$id][$locale] ?? null) === $number) {
                    continue;
                }
                $key = new RevisionKey(new DocumentKey($scope, (string) $id, $locale), $number);
                $body = app(DocumentRows::class)->read($scope, $key)->body;
                if ($body instanceof PageBody) {
                    $this->checkSlots($scope, $body->slots, $bindings);
                }
            }
        }
        return parent::advance($scope, $expected, $manifest);
    }

    private function checkSlots(SiteScope $site, array $slots, array $bindings): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->type === 'extension.notice') {
                    $id = $placement->origin['package'] ?? null;
                    $digest = $placement->origin['digest'] ?? null;
                    $version = $bindings[0]['grantVersion'] ?? null;
                    if (count($bindings) !== 1 || !is_string($id) || !is_string($digest) || !is_int($version)
                        || ($bindings[0]['packageId'] ?? null) !== $id || ($bindings[0]['digest'] ?? null) !== $digest
                        || ($bindings[0]['package'] ?? null) !== ReadGrant::reference($id, $digest, $version)
                        || !app(ReadGrant::class)->forRender($site, $bindings[0]['package'], $version)['allowed']) {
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
