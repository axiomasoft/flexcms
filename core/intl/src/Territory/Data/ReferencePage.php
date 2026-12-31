<?php

declare(strict_types=1);

namespace Flex\Intl\Territory\Data;

use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReferencePage
{
    public function __construct(public string $status, public JsonDocument $records, public ?ReferenceCursor $next, public ?string $snapshotId, public JsonDocument $provenance) {}
}
