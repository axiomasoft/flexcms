<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class SetupInput
{
    /**
     * @param  list<string>  $allowedStudioIssuers
     * @param  list<string>|null  $stage1Command
     */
    public function __construct(
        public string $installationId,
        public string $activationId,
        public string $operationId,
        public string $profile,
        public string $product,
        public string $domain,
        public string $desiredRelease,
        public bool $testMode,
        public InstallLocation $location,
        public DatabaseConnectionSpec $appDb,
        public DatabaseConnectionSpec $controlDb,
        public string $activationKey,
        public string $adminEmail,
        public string $adminPassword,
        public string $issuerBaseUrl,
        public string $catalogBaseUrl,
        public bool $allowStudio = false,
        public array $allowedStudioIssuers = [],
        public int $minFreeBytes = 10_485_760,
        public ?DateTimeImmutable $now = null,
        public ?array $stage1Command = null,
        public bool $dropAfterCommit = false,
        public ?string $stage1CommitToken = null,
    ) {}

    /**
     * Canonical non-secret intent object matching plan/examples/installer/install/intent.json.
     *
     * @return array<string, mixed>
     */
    public function intentPayload(): array
    {
        return [
            'installationId' => $this->installationId,
            'activationId' => $this->activationId,
            'operationId' => $this->operationId,
            'profile' => $this->profile,
            'product' => $this->product,
            'domain' => $this->domain,
            'testMode' => $this->testMode,
            'appMarker' => $this->appDb->marker,
            'controlMarker' => $this->controlDb->marker,
            'desiredRelease' => $this->desiredRelease,
        ];
    }

    public function intentHash(): string
    {
        return CanonicalJson::digest($this->intentPayload());
    }

    /**
     * @return list<string>
     */
    public function secrets(): array
    {
        $list = [
            $this->activationKey,
            $this->appDb->password,
            $this->controlDb->password,
            $this->adminPassword,
        ];

        return array_values(array_filter($list, static fn (string $v): bool => $v !== ''));
    }
}
