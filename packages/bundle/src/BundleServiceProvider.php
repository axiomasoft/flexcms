<?php

declare(strict_types=1);

namespace Flex\Bundle;

use Flex\Access\Contracts\AccessChecker;
use Flex\Bundle\Console\BundleExportCommand;
use Flex\Bundle\Console\BundleImportCommand;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Bundle\SiteBundle\SiteBundleExporter;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Dam\Contracts\AssetManager;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Redirects\RedirectRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class BundleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, BundleSchemaSets::class);

        $this->app->singleton(BundleJobRepository::class);
        $this->app->bind(SiteBundleExporter::class, static fn (Application $app): SiteBundleExporter => new SiteBundleExporter(
            connection: $app->make(ConnectionInterface::class),
            jobs: $app->make(BundleJobRepository::class),
            blueprints: $app->make(BlueprintRepository::class),
            sealRevision: SealRevision::forConnection(
                $app->make(ConnectionInterface::class),
                $app->make(AccessChecker::class),
                $app->make(CollectReferences::class),
            ),
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
            releases: $app->make(ReleaseRepository::class),
            redirects: $app->make(RedirectRepository::class),
            forms: $app->make(FormsRepository::class),
        ));
        $this->app->bind(SiteBundleImporter::class, static function (Application $app): SiteBundleImporter {
            $config = $app->make('config');
            $rawMaxUnpacked = $config->get('flexcms.bundle.max_unpacked_bytes');
            $rawMaxBlob = $config->get('flexcms.bundle.max_blob_bytes');
            $rawMaxSection = $config->get('flexcms.bundle.max_section_bytes');

            $maxUnpackedBytes = is_int($rawMaxUnpacked) && $rawMaxUnpacked > 0
                ? $rawMaxUnpacked
                : (is_numeric($rawMaxUnpacked) && (int) $rawMaxUnpacked > 0
                    ? (int) $rawMaxUnpacked
                    : SiteBundleImporter::DEFAULT_MAX_UNPACKED_BYTES);
            $maxBlobBytes = is_int($rawMaxBlob) && $rawMaxBlob > 0
                ? $rawMaxBlob
                : (is_numeric($rawMaxBlob) && (int) $rawMaxBlob > 0
                    ? (int) $rawMaxBlob
                    : SiteBundleImporter::DEFAULT_MAX_BLOB_BYTES);
            $maxSectionBytes = is_int($rawMaxSection) && $rawMaxSection > 0
                ? $rawMaxSection
                : (is_numeric($rawMaxSection) && (int) $rawMaxSection > 0
                    ? (int) $rawMaxSection
                    : SiteBundleImporter::DEFAULT_MAX_SECTION_BYTES);

            return new SiteBundleImporter(
                jobs: $app->make(BundleJobRepository::class),
                blueprints: $app->make(BlueprintRepository::class),
                compileType: $app->make(CompileType::class),
                documents: $app->make(DocumentManager::class),
                saveDraft: SaveDraft::forConnection(
                    $app->make(ConnectionInterface::class),
                    $app->make(AccessChecker::class),
                ),
                sealRevision: SealRevision::forConnection(
                    $app->make(ConnectionInterface::class),
                    $app->make(AccessChecker::class),
                    $app->make(CollectReferences::class),
                ),
                assets: $app->make(AssetManager::class),
                placements: $app->make(PlacementRepository::class),
                releases: $app->make(ReleaseRepository::class),
                redirects: $app->make(RedirectRepository::class),
                forms: $app->make(FormsRepository::class),
                settings: $app->make(CascadeSettingsStore::class),
                maxUnpackedBytes: $maxUnpackedBytes,
                maxBlobBytes: $maxBlobBytes,
                maxSectionBytes: $maxSectionBytes,
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                BundleExportCommand::class,
                BundleImportCommand::class,
            ]);
        }
    }
}
