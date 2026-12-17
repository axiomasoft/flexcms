<?php

declare(strict_types=1);

namespace App\Providers;

use App\Publication\ActiveImageUses;
use App\Publication\ExtensionDisplay;
use App\Publication\HideExtension;
use App\Publication\StudioPoints;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ContainsGrant;
use Illuminate\Support\ServiceProvider;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PreparePointSnapshot;

/**
 * Host composition root connecting CMS Publication to Media Publication, Studio Pickup, and Extensions (classes.md).
 * Never imports Storefront or Commerz in pure CMS.
 */
final class PublicationBindings extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\FlexCMS\Content\Editing\PrepareImages::class, \App\Publication\PreparePageImages::class);
        $this->app->scoped(ActiveImageUses::class, static fn ($app): ActiveImageUses => new ActiveImageUses(
            containsGrant: $app->make(ContainsGrant::class),
            generations: $app->make(GenerationRows::class),
        ));
        $this->app->scoped(ActiveGrantUses::class, static fn ($app): ActiveGrantUses => $app->make(ActiveImageUses::class));
        $this->app->scoped(Retention::class, static fn ($app): Retention => $app->make(ActiveImageUses::class));
        $this->app->scoped(\FlexCMS\MediaPublication\Contracts\ActiveImageLocations::class,
            static fn ($app) => $app->make(ActiveImageUses::class));

        $this->app->singleton(ExtensionDisplay::class);
        $this->app->singleton(ExtensionGate::class, static fn ($app): ExtensionGate => $app->make(ExtensionDisplay::class));

        $this->app->bind(HideExtension::class, static fn ($app): HideExtension => new HideExtension(
            prepareFallback: $app->make(PrepareExtensionFallback::class),
            publish: $app->make(Publish::class),
            generations: $app->make(GenerationRows::class),
            authorizer: $app->make(PublicationAuthorizer::class),
        ));

        if (class_exists(PreparePointSnapshot::class) && class_exists(ConfirmPointSnapshot::class)) {
            $this->app->scoped(StudioPoints::class, static fn ($app): StudioPoints => new StudioPoints(
                preparePointSnapshot: $app->make(PreparePointSnapshot::class),
                confirmPointSnapshot: $app->make(ConfirmPointSnapshot::class),
                listPickupPoints: $app->make(ListPickupPoints::class),
            ));
            $this->app->scoped(SnapshotVerifier::class, static fn ($app): SnapshotVerifier => $app->make(StudioPoints::class));
        }
    }
}
