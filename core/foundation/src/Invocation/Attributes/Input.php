<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Attributes;

use Attribute;

/**
 * Describes one input parameter of a typed operation beyond its PHP type.
 *
 * `min` and `max` bound the value of a number, the length of a string and the size of a list.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Input
{
    /**
     * @param  list<int|string>  $in  Allowed values.
     * @param  array<string, mixed>  $schema  JSON Schema of an `array` parameter, merged over the derived keywords.
     */
    public function __construct(
        public string $description = '',
        public int|float|null $min = null,
        public int|float|null $max = null,
        public array $in = [],
        public array $schema = [],
    ) {}
}
