<?php

declare(strict_types=1);

namespace Flex\Search\Data;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Search index document enforcing mandatory scope_id, locale, and visibility (DDL 01 §3.4).
 */
#[Api(since: '2.0')]
final readonly class ScopedSearchDocument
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
            throw new InvalidArgumentException('ScopedSearchDocument requires non-empty id, scopeId, and locale.');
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
