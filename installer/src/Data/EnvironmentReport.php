<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class EnvironmentReport
{
    /**
     * @param  list<string>  $checkedExtensions
     * @param  list<string>  $missingExtensions
     * @param  list<string>  $includedFiles
     * @param  list<string>  $errors
     */
    public function __construct(
        public bool $passed,
        public string $phpVersion,
        public string $sapi,
        public bool $is64Bit,
        public array $checkedExtensions,
        public array $missingExtensions,
        public int $freeDiskBytes,
        public int $requiredDiskBytes,
        public bool $sameFilesystem,
        public bool $appDbConnected,
        public bool $controlDbConnected,
        public bool $databasesSeparate,
        public bool $autoloadLoaded,
        public array $includedFiles,
        public array $errors,
        public ?string $firstErrorCode = null,
        public ?string $appDbIdentity = null,
        public ?string $controlDbIdentity = null,
        public ?string $appClusterId = null,
        public ?string $controlClusterId = null,
    ) {}
}
