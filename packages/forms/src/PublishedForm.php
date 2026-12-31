<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\Slot;
use Flex\Forms\Exceptions\FormException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;

final class PublishedForm
{
    /**
     * Check the immutable revision selected by the CURRENT release head, including withdrawal. No draft reads.
     *
     * @param  array{generation: int, page: string, locale: string, revision: int, form: string, sender: string, key: string}  $permit
     */
    public function assertCurrent(ExecutionContext $site, array $permit): void
    {
        $rows = app(ReleaseRepository::class);
        $head = $rows->head($site);
        if ($head->releaseNo !== $permit['generation']) {
            throw new FormException('form_changed', 409);
        }
        $manifest = $rows->load($site, $head);
        $revision = $manifest?->documents[$permit['page']][$permit['locale']] ?? null;
        if ($revision !== $permit['revision']) {
            throw new FormException('form_changed', 409);
        }
        $docKey = new DocumentKey($site, $permit['page'], $permit['locale']);
        $revKey = new RevisionKey($docKey, $revision);
        $rev = app(DocumentRepository::class)->read($site, $revKey);
        $body = $rev->body;
        if (! $body instanceof PageBody || ! $this->contains($body->slots, $permit['form'])) {
            throw new FormException('form_changed', 409);
        }
    }

    /** @param array<string, Slot> $slots */
    private function contains(array $slots, string $instance): bool
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if ($placement->instance === $instance && $placement->type === 'forms.contact' && $placement->schemaVersion === 1) {
                    return true;
                }
                if ($this->contains($placement->slots, $instance)) {
                    return true;
                }
            }
        }

        return false;
    }
}
