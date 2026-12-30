<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DeleteResult
{
    public function __construct(public bool $deleted, public bool $purgePending) {}
}
