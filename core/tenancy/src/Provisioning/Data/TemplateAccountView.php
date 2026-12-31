<?php

declare(strict_types=1);

namespace Flex\Tenancy\Provisioning\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TemplateAccountView
{
    public function __construct(public int $templateVersion, public string $clusterId, public string $databaseName) {}
}
