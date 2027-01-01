<?php

declare(strict_types=1);

namespace Flex\Forms\Data;

/** The browser supplies an opaque token. Only verified claims cross the publication boundary. */
final readonly class ContactPermit
{
    public function __construct(
        public int $generation,
        public string $page,
        public string $locale,
        public int $revision,
        public string $form,
        public string $sender,
        public string $key,
    ) {}
}
