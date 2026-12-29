<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\PrepareImages;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Media\Publication\PlacementRef;
use FlexCMS\Media\Publication\PreparedPlacement;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

final readonly class PanelChanges
{
    public function __construct(
        private DocumentRepository $rows,
        private SealRevision $seal,
        private PrepareImages $images,
        private BlockRegistry $registry,
    ) {}

    /** @return list<string> */
    public static function locales(SiteScope $site, ?Manifest $base): array
    {
        $supported = $base instanceof Manifest && $base->supportedLocales !== [] ? $base->supportedLocales : ['ru', 'en'];

        return array_values(array_unique([$site->locale, ...$supported]));
    }

    /**
     * @param  list<string>  $locales
     * @return array{DocumentKey, string}
     */
    private function selection(SiteScope $site, array $locales, mixed $choice): array
    {
        if (! is_string($choice) || preg_match('/^([^:]+):([^:]+):([1-9][0-9]*)$/D', $choice, $match) !== 1
            || ! in_array($match[2], $locales, true)) {
            throw new PublicationException('invalid_selection');
        }

        return [new DocumentKey($site, $match[1], $match[2]), $match[3]];
    }

    /**
     * @param  list<string>  $drafts
     * @param  list<string>  $withdraw
     */
    public function drafts(SiteScope $site, Viewer $viewer, ?Manifest $base, string $theme, array $drafts, array $withdraw): ChangeSet
    {
        if (! isset($this->registry->themes[$theme])
            || ($drafts === [] && $withdraw === [] && (! $base instanceof Manifest || $theme === $base->theme))) {
            throw new PublicationException('invalid_selection');
        }

        $locales = self::locales($site, $base);
        $selected = $sections = $removed = [];
        foreach ($this->rows->sectionIds($site) as $id) {
            foreach ($base->nodes[$id] ?? [] as $locale => $revision) {
                $key = new RevisionKey(new DocumentKey($site, $id, $locale), $revision);
                $body = $this->rows->read($site, $key)->body;
                if ($body instanceof SectionBody) {
                    $sections[$locale][$id] = $body->values;
                }
            }
        }
        foreach ($drafts as $choice) {
            [$key, $version] = $this->selection($site, $locales, $choice);
            if (isset($selected[$key->storageKey()])) {
                throw new PublicationException('invalid_selection');
            }
            $draft = $this->rows->readDraft($site, $key);
            if (! $draft instanceof DraftDocument || (string) $draft->version !== $version) {
                throw new PublicationException('stale_draft', 409);
            }
            $selected[$key->storageKey()] = $draft;
            if ($draft->body instanceof SectionBody) {
                $sections[$key->locale][$key->nodeId] = $draft->body->values;
            }
        }
        foreach ($withdraw as $choice) {
            [$document, $version] = $this->selection($site, $locales, $choice);
            $id = $document->nodeId;
            $locale = $document->locale;
            $revision = $base->nodes[$id][$locale] ?? null;
            if (isset($selected[$document->storageKey()]) || isset($removed[$id][$locale]) || $revision === null) {
                throw new PublicationException('invalid_withdrawal');
            }
            if ((string) $revision !== $version) {
                throw new PublicationException('stale_revision', 409);
            }
            $key = new RevisionKey($document, $revision);
            if (! $this->rows->read($site, $key)->body instanceof PageBody) {
                throw new PublicationException('invalid_withdrawal');
            }
            $removed[$id][$locale] = $key->revision;
        }

        $defaults = EffectiveValuesResolver::resolveThemeDefaults($this->registry, $theme);
        $revisions = [];
        /** @var list<PreparedPlacement> $grants */
        $grants = [];
        /** @var array<string, array<string, mixed>> $snapshots */
        $snapshots = [];
        foreach ($selected as $draft) {
            $id = $draft->key->nodeId;
            $locale = $draft->key->locale;
            $key = $this->seal->handle($site, $viewer, new SealRequest($id, $locale, $draft->version),
                $sections[$locale] ?? [], $base->lockedValues ?? [], $defaults);
            $revisions[$id][$locale] = $key->revision;
            if (! $draft->body instanceof PageBody) {
                continue;
            }
            // Conversion and snapshot preparation run after SealRevision has committed.
            $references = $this->rows->readReferences($site, $key);
            if (in_array('file', array_column($references->entries, 'kind'), true)) {
                foreach ($this->images->handle($site, $viewer, $key) as $grant) {
                    if ($grant instanceof PreparedPlacement) {
                        $grants[] = $grant;
                    }
                }
            }
            $page = $this->rows->read($site, $key);
            if (! $page->body instanceof PageBody) {
                continue;
            }
            $snapshotRegistry = app()->bound(BlockSnapshotRegistry::class) ? app(BlockSnapshotRegistry::class) : null;
            foreach ($this->collections($page->body->slots, $snapshotRegistry) as [$provider, $name]) {
                $prepared = $provider->prepareSnapshot($site, $viewer, $name, $base);
                if ($prepared !== null) {
                    $snapshots[$name] ??= $prepared;
                }
            }
        }
        $reservedSubtrees = app()->bound(ReservedSubtreeRegistry::class)
            ? app(ReservedSubtreeRegistry::class)->all()
            : [];

        return new ChangeSet($base?->generation, $revisions, $snapshots, $grants, $theme, $this->registry->releaseId,
            reservedSubtrees: $reservedSubtrees, supportedLocales: $locales,
            withdrawals: $removed);
    }

    /**
     * Includes implicit collection defaults on nested blocks.
     *
     * @param  array<string, Slot>  $slots
     * @return \Generator<int, array{0: BlockSnapshotProvider, 1: string}>
     */
    private function collections(array $slots, ?BlockSnapshotRegistry $registry): \Generator
    {
        if (! $registry instanceof BlockSnapshotRegistry) {
            return;
        }
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $provider = $registry->forBlock($placement->type);
                if ($provider instanceof BlockSnapshotProvider) {
                    foreach ($provider->requiredCollections($placement) as $col) {
                        yield [$provider, $col];
                    }
                }
                yield from $this->collections($placement->slots, $registry);
            }
        }
    }

    public function restore(Manifest $base, Manifest $source): ChangeSet
    {
        if ($source->generation >= $base->generation) {
            throw new PublicationException('invalid_generation');
        }
        $removed = [];
        foreach ($base->nodes as $id => $locales) {
            foreach (array_diff_key($locales, $source->nodes[$id] ?? []) as $locale => $revision) {
                $removed[$id][$locale] = $revision;
            }
        }
        // Recheck the exact historical grants through Publication. Never mint a replacement for a revoked use.
        $grants = [];
        foreach ($source->grants as $g) {
            if (! is_array($g)) {
                continue;
            }
            $grants[] = new PreparedPlacement(
                new PlacementRef($g['grantId'], $g['version']), $g['consumer'], $g['useId'], $g['profile'],
                $g['sha256'], $g['mimeType'], $g['sizeBytes'], $g['width'], $g['height'],
            );
        }

        $reservedSubtrees = app()->bound(ReservedSubtreeRegistry::class)
            ? app(ReservedSubtreeRegistry::class)->all()
            : [];

        return new ChangeSet($base->generation, $source->nodes, $source->snapshots, $grants,
            $source->theme, $source->release, purpose: 'rollback', reservedSubtrees: $reservedSubtrees,
            supportedLocales: $base->supportedLocales, withdrawals: $removed);
    }
}
