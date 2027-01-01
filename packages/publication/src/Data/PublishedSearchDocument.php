<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use InvalidArgumentException;

/**
 * Published page search projection DTO scoped by site, locale, and visibility,
 * keeping `flexcms/publication` independent of the optional `flexcms/search` package.
 */
final readonly class PublishedSearchDocument
{
    /** @var list<string> */
    public const array ALLOWED_VISIBILITIES = ['public', 'internal', 'admin_only', 'secret'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $scopeId,
        public string $locale,
        public string $visibility,
        public array $payload = [],
    ) {
        if ($id === '' || $scopeId === '' || $locale === '') {
            throw new InvalidArgumentException('PublishedSearchDocument requires non-empty id, scopeId, and locale.');
        }

        if (! in_array($visibility, self::ALLOWED_VISIBILITIES, true)) {
            throw new InvalidArgumentException("Invalid search visibility [{$visibility}].");
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->payload,
            'id' => $this->id,
            'scope_id' => $this->scopeId,
            'locale' => $this->locale,
            'visibility' => $this->visibility,
        ];
    }
}
