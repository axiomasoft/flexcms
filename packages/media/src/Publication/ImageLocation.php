<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

use InvalidArgumentException;

final readonly class ImageLocation
{
    public function __construct(
        public string $locale,
        public string $instance,
        public string $fieldId,
    ) {}

    /** The historical manifest key is scoped by page and locale outside this hash. */
    public function locationHash(): string
    {
        return hash('sha256', json_encode([$this->instance, $this->fieldId], JSON_THROW_ON_ERROR));
    }

    /** Keep the location readable in the picker. The unique index also includes owner and file. */
    public function slotKey(int $version): string
    {
        $key = "p1:{$version}:{$this->locale}:{$this->instance}:{$this->fieldId}";
        if (strlen($key) > 128 || str_contains($this->locale, ':') || str_contains($this->instance, ':')) {
            throw new InvalidArgumentException('Invalid page image location.');
        }

        return $key;
    }

    public static function fromSlotKey(string $key, int $version): ?self
    {
        $parts = explode(':', $key, 5);
        if (count($parts) !== 5 || $parts[0] !== 'p1' || $parts[1] !== (string) $version
            || strlen($key) > 128 || in_array('', $parts, true)) {
            return null;
        }

        return new self($parts[2], $parts[3], $parts[4]);
    }
}
