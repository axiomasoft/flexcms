<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\Revision;
use Flex\Foundation\Context\ExecutionContext;

/** Documents of the active release and of its candidate. A revision is immutable, so both share it. */
final readonly class ReleaseRevisions
{
    /**
     * @param  array<string, array<string, Revision>>  $before
     * @param  array<string, array<string, Revision>>  $after
     */
    private function __construct(
        public array $before,
        public array $after,
    ) {}

    /**
     * @param  array<string, array<string, int>>  $before
     * @param  array<string, array<string, int>>  $after
     */
    public static function load(DocumentRepository $documents, ExecutionContext $scope, array $before, array $after): self
    {
        $active = $documents->readMany($scope, $before);
        // A stable order keeps errors and permission checks independent of the stored map.
        ksort($after, SORT_STRING);
        $changed = [];
        foreach ($after as $nodeId => $locales) {
            foreach ($locales as $locale => $revision) {
                if (($before[$nodeId][$locale] ?? null) !== $revision) {
                    $changed[$nodeId][$locale] = $revision;
                }
            }
        }
        $loaded = $documents->readMany($scope, $changed);
        $candidate = [];
        foreach ($after as $nodeId => $locales) {
            ksort($locales, SORT_STRING);
            foreach (array_keys($locales) as $locale) {
                $candidate[$nodeId][$locale] = $loaded[$nodeId][$locale] ?? $active[$nodeId][$locale];
            }
        }

        return new self($active, $candidate);
    }
}
