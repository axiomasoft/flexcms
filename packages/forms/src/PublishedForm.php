<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;

final class PublishedForm
{
    /** Check the immutable revision selected by the CURRENT head, including withdrawal. No draft reads. */
    public function assertCurrent(SiteScope $site, array $permit): void
    {
        $rows = app(GenerationRepository::class);
        $head = $rows->head($site);
        if ($head->generation !== $permit['generation']) {
            throw new Denied('form_changed', 409);
        }
        $manifest = $rows->load($site, $head);
        if (($manifest?->nodes[$permit['page']][$permit['locale']] ?? null) !== $permit['revision']) {
            throw new Denied('form_changed', 409);
        }
        $body = app(DocumentRepository::class)->read($site, new RevisionKey(
            new DocumentKey($site, $permit['page'], $permit['locale']), $permit['revision']))->body;
        if (! $body instanceof PageBody || ! $this->contains($body->slots, $permit['form'])) {
            throw new Denied('form_changed', 409);
        }
    }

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
