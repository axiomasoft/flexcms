<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class ConfigurationRef
{
    public function __construct(
        public string $configPath,
        public string $appKeyPath,
        public string $configDigest,
        public string $appKeyFingerprint,
        public bool $createdNewKey,
        public ?string $dbCredentialsPath = null,
        public ?string $adminBootstrapPath = null,
    ) {}
}
