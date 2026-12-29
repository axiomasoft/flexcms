<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Documents\Contracts\MessageNodePayload;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Inline, render-only payload for the `chatom.link-card` built-in: a frozen URL
 * preview card (a snapshot — the whole payload lives in the node attrs, no child
 * row). A trivial proof that the registry validates a typed payload end-to-end
 * without needing child tables.
 *
 * Hand-rolled `final readonly` DTO using readonly values — core stays illuminate/*
 * only, no spatie/laravel-data.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class LinkCardData implements MessageNodePayload
{
    public function __construct(
        public string $url,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $imageUrl = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            url: is_string($data['url'] ?? null) ? $data['url'] : '',
            title: is_string($data['title'] ?? null) ? $data['title'] : null,
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
            imageUrl: is_string($data['imageUrl'] ?? null) ? $data['imageUrl'] : null,
        );
    }

    /**
     * @return array{url: string, title: string|null, description: string|null, imageUrl: string|null}
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'title' => $this->title,
            'description' => $this->description,
            'imageUrl' => $this->imageUrl,
        ];
    }

    /**
     * The card requires an http(s) URL; title/description/image are optional. The
     * imageUrl, when present, is itself protocol-allowlisted — never rendered raw.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'url', 'starts_with:http://,https://', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1024'],
            'imageUrl' => ['nullable', 'string', 'url', 'starts_with:http://,https://', 'max:2048'],
        ];
    }
}
