<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class ActivationRequest
{
    public function __construct(
        public string $activationId,
        public string $installationId,
        public string $product,
        public string $profile,
        public string $domain,
        public string $intentHash,
        public string $protocolVersion = 'v1',
        public ?string $stage1CommitToken = null,
        public bool $dropAfterCommit = false,
    ) {}
}
