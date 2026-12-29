<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Packman\Attributes\Internal;

#[Internal]
final readonly class SearchProjectionSettings
{
    public function __construct(public ?string $destination, public int $generation = 1) {}
}
