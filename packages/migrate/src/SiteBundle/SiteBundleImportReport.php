<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\SiteBundle;

final readonly class SiteBundleImportReport
{
    /**
     * @param  array<string, string>  $documentIdMap
     * @param  array<string, string>  $fileIdMap
     * @param  array<string, string>  $placementIdMap
     * @param  array<string, string>  $formIdMap
     */
    public function __construct(
        public string $jobId,
        public string $bundleDigest,
        public int $blueprintsImported,
        public int $mediaFilesImported,
        public int $documentsImported,
        public int $revisionsImported,
        public int $placementsImported,
        public int $formsImported,
        public int $redirectsImported,
        public int $settingsImported,
        public ?int $releaseNo,
        public bool $referenceMultisetVerified,
        public array $documentIdMap,
        public array $fileIdMap,
        public array $placementIdMap,
        public array $formIdMap,
    ) {}
}
