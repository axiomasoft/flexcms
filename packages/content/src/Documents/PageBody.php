<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class PageBody
{
    /**
     * @param  array<string, mixed>  $seo
     * @param  array<string, Slot>  $slots
     */
    public function __construct(
        public ?string $parentId,
        public string $slug,
        public array $seo,
        public array $slots,
    ) {
        if ($slug === '' || mb_strlen($slug) > 120 || strpbrk($slug, "/\\\0<>") !== false) {
            throw new ContentException('invalid_slug', 422, "Invalid page slug '{$slug}'.");
        }
        if ($parentId !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $parentId) !== 1) {
            throw new ContentException('invalid_parent_id', 422, "Invalid parentId '{$parentId}'.");
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $parentId = $data['parentId'] ?? null;
        if ($parentId !== null && ! is_string($parentId)) {
            throw new ContentException('invalid_parent_id', 422, 'parentId must be string or null.');
        }
        $slug = $data['slug'] ?? null;
        if (! is_string($slug)) {
            throw new ContentException('invalid_slug', 422, 'Page slug must be a string.');
        }
        $seo = StrictJsonDecoder::normalizeMap($data['seo'] ?? [], 'invalid_seo', 'Page seo must be an object.');
        $allowedSeo = [
            'title',
            'description',
            'index',
            'canonical',
            'ogTitle',
            'ogDescription',
            'ogImage',
            'ogImageId',
            'ogType',
            'twitterCard',
            'robots',
            'jsonLd',
            'layout',
        ];
        foreach (array_keys($seo) as $k) {
            if (! in_array($k, $allowedSeo, true)) {
                throw new ContentException('unknown_field', 422, "Unknown seo field '{$k}'.");
            }
        }
        $slotsData = StrictJsonDecoder::normalizeMap($data['slots'] ?? null, 'invalid_slots', 'Page slots must be an object.');
        $slots = [];
        foreach ($slotsData as $slotName => $placementsData) {
            if (! is_array($placementsData)) {
                throw new ContentException('invalid_slots', 422, 'Invalid page slot entry.');
            }
            $slots[$slotName] = Slot::fromArray($slotName, $placementsData);
        }

        return new self($parentId, $slug, $seo, $slots);
    }

    /** @param array<string, Slot> $slots */
    public function withSlots(array $slots): self
    {
        return new self($this->parentId, $this->slug, $this->seo, $slots);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $serializedSlots = [];
        foreach ($this->slots as $name => $slot) {
            $serializedSlots[$name] = $slot->toArray();
        }

        return [
            'parentId' => $this->parentId,
            'slug' => $this->slug,
            'seo' => $this->seo === [] ? new \stdClass : $this->seo,
            'slots' => $serializedSlots === [] ? new \stdClass : $serializedSlots,
        ];
    }
}
