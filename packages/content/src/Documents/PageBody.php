<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class PageBody
{
    /**
     * @param array<string, mixed> $seo
     * @param array<string, Slot> $slots
     */
    public function __construct(
        public ?string $parentId,
        public string $slug,
        public array $seo,
        public array $slots,
    ) {
        if (trim($slug) === '' || in_array($slug, ['.', '..'], true) || mb_strlen($slug) > 120 || preg_match('/[\s\x00-\x1f\x7f\/\\\\<>?#%]/u', $slug) !== 0) {
            throw new ContentException('invalid_slug', 422, "Invalid page slug '{$slug}'.");
        }
        foreach ($seo as $field => $value) {
            $valid = match ($field) {
                'title' => is_string($value) && mb_strlen($value) <= 255 && !str_contains($value, "\0"),
                'description' => is_string($value) && mb_strlen($value) <= 2000 && !str_contains($value, "\0"),
                'index' => is_bool($value),
                default => false,
            };
            if (!$valid) {
                throw new ContentException('invalid_seo', 422, 'Invalid page SEO field.', [['field' => 'seo.'.$field, 'code' => 'invalid_seo']]);
            }
        }
        if ($parentId !== null && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $parentId)) {
            throw new ContentException('invalid_parent_id', 422, "Invalid parentId '{$parentId}'.");
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $parentId = $data['parentId'] ?? null;
        if ($parentId !== null && !is_string($parentId)) {
            throw new ContentException('invalid_parent_id', 422, 'parentId must be string or null.');
        }
        $slug = $data['slug'] ?? null;
        if (!is_string($slug)) {
            throw new ContentException('invalid_slug', 422, 'Page slug must be a string.');
        }
        $seo = StrictJsonDecoder::normalizeMap($data['seo'] ?? [], 'invalid_seo', 'Page seo must be an object.');
        $allowedSeo = ['title', 'description', 'index'];
        foreach (array_keys($seo) as $k) {
            if (!in_array($k, $allowedSeo, true)) {
                throw new ContentException('unknown_field', 422, "Unknown seo field '{$k}'.");
            }
        }
        $slotsData = StrictJsonDecoder::normalizeMap($data['slots'] ?? null, 'invalid_slots', 'Page slots must be an object.');
        $slots = [];
        foreach ($slotsData as $slotName => $placementsData) {
            if (!is_string($slotName) || !is_array($placementsData)) {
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
            'seo' => $this->seo === [] ? new \stdClass() : $this->seo,
            'slots' => $serializedSlots === [] ? new \stdClass() : $serializedSlots,
        ];
    }
}
