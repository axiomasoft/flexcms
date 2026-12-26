<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class InstallLocation
{
    public string $rootDir;

    public string $privateDir;

    public string $releasesDir;

    public string $sharedDir;

    public string $stagingDir;

    public string $currentLink;

    public function __construct(
        string $rootDir,
        ?string $privateDir = null,
        ?string $releasesDir = null,
        ?string $sharedDir = null,
        ?string $stagingDir = null,
        ?string $currentLink = null,
    ) {
        $this->rootDir = rtrim($rootDir, '/');
        $this->privateDir = rtrim($privateDir ?? ($this->rootDir.'/private'), '/');
        $this->releasesDir = rtrim($releasesDir ?? ($this->rootDir.'/releases'), '/');
        $this->sharedDir = rtrim($sharedDir ?? ($this->rootDir.'/shared'), '/');
        $this->stagingDir = rtrim($stagingDir ?? ($this->privateDir.'/staging'), '/');
        $this->currentLink = rtrim($currentLink ?? ($this->rootDir.'/current'), '/');
    }

    public function lockPath(): string
    {
        return $this->privateDir.'/install.lock';
    }

    public function statePath(): string
    {
        return $this->privateDir.'/state.json';
    }

    public function keypairPath(): string
    {
        return $this->privateDir.'/install.key';
    }

    public function verifiedDir(): string
    {
        return $this->privateDir.'/verified';
    }

    public function diagnosticLogPath(): string
    {
        return $this->privateDir.'/setup.log';
    }

    public function sharedConfigPath(): string
    {
        return $this->sharedDir.'/config/installation.json';
    }

    public function appKeyPath(): string
    {
        return $this->sharedDir.'/secrets/app.key';
    }

    public function dbCredentialsPath(): string
    {
        return $this->sharedDir.'/secrets/db-credentials.json';
    }

    public function adminBootstrapPath(): string
    {
        return $this->sharedDir.'/secrets/admin-bootstrap.json';
    }

    public function trustRootsPath(): string
    {
        return $this->privateDir.'/trust-roots.json';
    }
}
