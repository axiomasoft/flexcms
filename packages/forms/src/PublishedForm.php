<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\Slot;
use Flex\Forms\Data\ContactPermit;
use Flex\Forms\Exceptions\FormException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;

final readonly class PublishedForm
{
    public function __construct(private ReleaseRepository $releases, private DocumentRepository $documents) {}

    /** Called inside the same transaction that writes the form or submission. */
    public function lockCurrent(ExecutionContext $site, ContactPermit $permit): void
    {
        $this->releases->sharedLockHead($site);
        $this->assertCurrent($site, $permit);
    }

    /** Check the immutable revision selected by the current head, including withdrawals. */
    public function assertCurrent(ExecutionContext $site, ContactPermit $permit): void
    {
        $head = $this->releases->head($site);
        if ($head->releaseNo !== $permit->generation) {
            throw new FormException('form_changed', 409);
        }
        $manifest = $this->releases->load($site, $head);
        $revision = $manifest?->documents[$permit->page][$permit->locale] ?? null;
        if ($revision !== $permit->revision) {
            throw new FormException('form_changed', 409);
        }
        $docKey = new DocumentKey($site, $permit->page, $permit->locale);
        $revKey = new RevisionKey($docKey, $revision);
        $rev = $this->documents->read($site, $revKey);
        $body = $rev->body;
        if (! $body instanceof PageBody || ! $this->contains($body->slots, $permit->form)) {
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
