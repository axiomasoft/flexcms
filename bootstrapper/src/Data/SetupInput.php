<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper\Data;

use DateTimeImmutable;
use FlexCMS\Trust\Clients\Data\InstallLocation;
use FlexCMS\Trust\Verify\CanonicalJson;

final readonly class SetupInput
{
    /**
     * @param  list<string>  $allowedStudioIssuers
     * @param  list<string>|null  $stage1Command
     */
    public function __construct(
        public ?string $installationId,
        public ?string $activationId,
        public ?string $operationId,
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
        public ?int $minFreeBytes = null,
        public ?DateTimeImmutable $now = null,
        public ?array $stage1Command = null,
        public bool $dropAfterCommit = false,
        public ?string $stage1CommitToken = null,
    ) {}

    public function withResolvedIds(string $installationId, string $activationId, string $operationId): self
    {
        return new self(
            installationId: $installationId,
            activationId: $activationId,
            operationId: $operationId,
            profile: $this->profile,
            product: $this->product,
            domain: $this->domain,
            desiredRelease: $this->desiredRelease,
            testMode: $this->testMode,
            location: $this->location,
            appDb: $this->appDb,
            controlDb: $this->controlDb,
            activationKey: $this->activationKey,
            adminEmail: $this->adminEmail,
            adminPassword: $this->adminPassword,
            issuerBaseUrl: $this->issuerBaseUrl,
            catalogBaseUrl: $this->catalogBaseUrl,
            allowStudio: $this->allowStudio,
            allowedStudioIssuers: $this->allowedStudioIssuers,
            minFreeBytes: $this->minFreeBytes,
            now: $this->now,
            stage1Command: $this->stage1Command,
            dropAfterCommit: $this->dropAfterCommit,
            stage1CommitToken: $this->stage1CommitToken,
        );
    }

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
