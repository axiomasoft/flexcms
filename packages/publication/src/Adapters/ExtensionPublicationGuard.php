<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\Slot;
use Flex\Extensions\ReadGrant;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PublicationGuard;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ScopeContext;
use Flex\Render\Data\BlockRegistry;

final readonly class ExtensionPublicationGuard implements PublicationGuard
{
    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
        private ReadGrant $grants,
        private ?BlockRegistry $blocks = null,
    ) {}

    public function assertCanAdvance(object $scope, ExpectedHead $expected, Manifest $manifest): void
    {
        if (! $this->blocks instanceof BlockRegistry || ! isset($this->blocks->blocks['extension.notice'])) {
            return;
        }

        $ctx = ScopeContext::from($scope)->toExecutionContext();
        $before = $this->releases->load($ctx, $this->releases->head($ctx));
        $sameBindings = $before instanceof Manifest && $before->activeExtensions === $manifest->activeExtensions;
        $bindings = array_values(array_filter(
            $manifest->activeExtensions,
            static fn (array $entry): bool => ($entry['blockType'] ?? null) === 'extension.notice',
        ));

        foreach ($manifest->nodes as $id => $locales) {
            foreach ($locales as $locale => $number) {
                if ($sameBindings && ($before->nodes[$id][$locale] ?? null) === $number) {
                    continue;
                }
                $key = new RevisionKey(new DocumentKey($ctx, $id, $locale), $number);
                $body = $this->documents->read($ctx, $key)->body;
                if ($body instanceof PageBody) {
                    $this->checkSlots($ctx, $body->slots, $bindings);
                }
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<array<string, mixed>>  $bindings
     */
    private function checkSlots(ExecutionContext $site, array $slots, array $bindings): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->type === 'extension.notice') {
                    $id = $placement->origin['package'] ?? null;
                    $digest = $placement->origin['digest'] ?? null;
                    $version = $bindings[0]['grantVersion'] ?? null;
                    $package = $bindings[0]['package'] ?? null;
                    if (
                        count($bindings) !== 1
                        || ! is_string($id)
                        || ! is_string($digest)
                        || ! is_int($version)
                        || ! is_string($package)
                        || ($bindings[0]['packageId'] ?? null) !== $id
                        || ($bindings[0]['digest'] ?? null) !== $digest
                        || $package !== ReadGrant::reference($id, $digest, $version)
                        || ! $this->grants->forRender($site, $package, $version)['allowed']
                    ) {
                        throw new PublicationException('extension_unavailable', 409, 'Confirm the current notice binding.');
                    }
                }
                if ($placement->slots !== []) {
                    $this->checkSlots($site, $placement->slots, $bindings);
                }
            }
        }
    }
}
