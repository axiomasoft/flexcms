<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Provisioning\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class QualifiedTemplate
{
    public function __construct(
        public string $clusterId,
        public string $templateId,
        public int $templateVersion,
        public string $artifactDigest,
    ) {}
}
