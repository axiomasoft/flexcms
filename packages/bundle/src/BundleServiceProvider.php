<?php

declare(strict_types=1);

namespace Flex\Bundle;

use Flex\Access\Contracts\AccessChecker;
use Flex\Bundle\Config\ArchiveLimitsConfigSection;
use Flex\Bundle\Console\BundleExportCommand;
use Flex\Bundle\Console\BundleImportCommand;
use Flex\Bundle\Data\ArchiveLimits;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Bundle\SiteBundle\BundleAccess;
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
use Flex\Foundation\Config\Laravel\Configuration;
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
        Configuration::register($this->app, new ArchiveLimitsConfigSection);
        SchemaExtensions::registerProviders($this->app, BundleSchemaSets::class);

        $this->app->scoped(BundleJobRepository::class);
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
        $this->app->bind(SiteBundleImporter::class, static fn (Application $app): SiteBundleImporter => new SiteBundleImporter(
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
            access: $app->make(BundleAccess::class),
            limits: $app->make(ArchiveLimits::class),
        ));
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
