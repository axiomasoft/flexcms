<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper\Data;

use FlexCMS\Trust\Clients\Data\LocalState;

final readonly class SetupResult
{
    /**
     * @param  list<string>  $includedFilesBeforeHandoff
     * @param  array<string, scalar|null>  $diagnostics
     */
    public function __construct(
        public bool $ok,
        public string $stage,
        public ?string $errorCode,
        public string $operatorAction,
        public string $message,
        public ?string $operationId = null,
        public ?string $installationId = null,
        public ?string $activationId = null,
        public ?string $verifiedTreePath = null,
        public ?string $configPath = null,
        public ?string $privateStatePath = null,
        public ?LocalState $localState = null,
        public ?StageResult $stageResult = null,
        public array $includedFilesBeforeHandoff = [],
        public array $diagnostics = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'stage' => $this->stage,
            'errorCode' => $this->errorCode,
            'operatorAction' => $this->operatorAction,
            'message' => $this->message,
            'operationId' => $this->operationId,
            'installationId' => $this->installationId,
            'activationId' => $this->activationId,
            'verifiedTreePath' => $this->verifiedTreePath,
            'configPath' => $this->configPath,
            'privateStatePath' => $this->privateStatePath,
            'autoloadLoadedBeforeHandoff' => $this->hasVendorAutoload($this->includedFilesBeforeHandoff),
            'diagnostics' => $this->diagnostics,
        ];
    }

    /**
     * @param  list<string>  $files
     */
    private function hasVendorAutoload(array $files): bool
    {
        foreach ($files as $file) {
            if (str_contains(str_replace('\\', '/', $file), '/vendor/autoload.php')) {
                return true;
            }
        }

        return false;
    }
}
