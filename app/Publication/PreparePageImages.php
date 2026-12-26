<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\PrepareImages;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\MediaPublication\PreparedGrant;
use FlexCMS\MediaPublication\PrepareSourceUse;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/** Host wiring for T38: pass the returned W1 receipts to ChangeSet::grants. */
final readonly class PreparePageImages implements PrepareImages
{
    /** @return list<PreparedGrant> */
    public function handle(SiteScope $site, Viewer $viewer, RevisionKey $key): array
    {
        app(ContentAuthorizer::class)->assertAllowed($site, $viewer, 'publish', $key->document->nodeId);
        if (! $key->document->scope->equals($site) || $key->document->locale !== $site->locale) {
            throw new Denied('revision', 404);
        }
        $revision = app(DocumentRepository::class)->read($site, $key);
        if (! $revision->body instanceof PageBody) {
            return [];
        }
        /** @var list<array{0: string, 1: string, 2: string}> $images */
        $images = [];
        /** @param  array<string, Slot>  $slots */
        $walk = static function (array $slots) use (&$walk, &$images): void {
            /** @var array<string, Slot> $slots */
            foreach ($slots as $slot) {
                foreach ($slot->placements as $placement) {
                    foreach ($placement->overrides as $field => $value) {
                        if (is_array($value) && is_string($value['fileRef'] ?? null)) {
                            $images[] = [$value['fileRef'], $placement->instance, $field];
                        }
                    }
                    $walk($placement->slots);
                }
            }
        };
        $walk($revision->body->slots);
        if ($images === []) {
            return [];
        }
        $consumer = app(PageConsumers::class)->resolve($site, $key->document->nodeId, $revision->body->slug)?->id;
        if (! is_string($consumer)) {
            throw new Denied('media_consumer_unbound', 409);
        }
        $grants = [];
        foreach ($images as [$file, $instance, $field]) {
            $grants[] = app(PrepareSourceUse::class)->handle($site, $viewer, $file, $consumer, $instance, $field);
        }

        return $grants;
    }
}
