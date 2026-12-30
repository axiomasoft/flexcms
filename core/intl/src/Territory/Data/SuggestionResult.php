<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Data;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SuggestionResult
{
    public function __construct(public string $status, public JsonDocument $suggestions, public ?string $source, public JsonDocument $provenance) {}
}
