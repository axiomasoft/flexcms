<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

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

    /** The database unique key includes the page and file but neither locale nor version. */
    public function slotKey(int $version): string
    {
        return $version.':'.$this->locale.':'.$this->locationHash();
    }
}
