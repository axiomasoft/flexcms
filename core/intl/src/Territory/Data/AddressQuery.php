<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AddressQuery
{
    public function __construct(
        public string $text,
        public string $locale,
        public ?string $country,
        public string $consentReference,
    ) {}
}
