<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Json;

/** @internal Preserves empty objects and member names PHP's stdClass cannot represent. */
final readonly class JsonObject
{
    /** @param array<array-key, mixed> $members */
    public function __construct(public array $members) {}
}
