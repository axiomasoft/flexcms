<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Data;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class RateBatch
{
    /**
     * @param  list<RateSnapshot>  $snapshots
     */
    public function __construct(public array $snapshots, public int $expectedGeneration, public string $formatHash, public JsonDocument $sourceManifest) {}
}
