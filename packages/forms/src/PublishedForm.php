<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use ReflectionClass;

final class PublishedForm
{
    /**
     * Check the immutable revision selected by the CURRENT release head, including withdrawal. No draft reads.
     *
     * @param  array{generation: int, page: string, locale: string, revision: int, form: string, sender: string, key: string}  $permit
     */
    public function assertCurrent(object $site, array $permit): void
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
        $docKey = (new ReflectionClass(DocumentKey::class))->newInstanceArgs([$site, $permit['page'], $permit['locale']]);
        $revKey = new RevisionKey($docKey, $revision);
        $repo = app(DocumentRepository::class);
        $rev = (new ReflectionClass($repo))->getMethod('read')->invokeArgs($repo, [$site, $revKey]);
        $body = is_object($rev) && property_exists($rev, 'body') ? $rev->body : null;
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
