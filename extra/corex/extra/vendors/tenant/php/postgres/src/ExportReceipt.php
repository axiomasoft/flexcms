<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Packman\Attributes\Api;
use Tenant\Postgres\Enums\ExportState;

#[Api(since: '1.0')]
final readonly class ExportReceipt
{
    public function __construct(public ExportRef $exportRef, public ExportState $state, public ?ArchiveManifest $manifest) {}
}
