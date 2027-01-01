<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Access\Contracts\AccessChecker;
use Flex\Forms\Events\DeliverFormSubmissionConsumer;
use Flex\Forms\Filament\FormsPanelContribution;
use Flex\Forms\Http\ContactFormController;
use Flex\Forms\Http\SubmitFormController;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Forms\Retention\RetentionPruner;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\PublicBlockPresenterRegistry;
use Flex\Site\Http\SiteRoutes;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;
use Psr\Clock\ClockInterface;

final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        $this->app->singleton(FormsRepository::class);
        $this->app->singleton(PresentForm::class);
        $this->app->singleton(Inbox::class, static fn (Application $app): Inbox => new Inbox(
            repository: $app->make(FormsRepository::class),
            accessChecker: $app->make(AccessChecker::class),
        ));
        $this->app->singleton(RetentionPruner::class, static fn (Application $app): RetentionPruner => new RetentionPruner(
            forms: $app->make(FormsRepository::class),
            clock: $app->bound(ClockInterface::class) ? $app->make(ClockInterface::class) : null,
        ));
        $this->app->singleton(SubmitFormOperation::class, static fn (Application $app): SubmitFormOperation => new SubmitFormOperation(
            forms: $app->make(FormsRepository::class),
            clock: $app->bound(ClockInterface::class) ? $app->make(ClockInterface::class) : null,
            eventPublisher: $app->bound(EventPublisherInterface::class) ? $app->make(EventPublisherInterface::class) : null,
        ));
        $this->app->bind(DeliverFormSubmissionConsumer::class, static fn (Application $app): DeliverFormSubmissionConsumer => new DeliverFormSubmissionConsumer(
            forms: $app->make(FormsRepository::class),
            notifications: $app->bound(NotificationCenter::class) ? $app->make(NotificationCenter::class) : null,
            webhookSigner: $app->bound(WebhookSigner::class) ? $app->make(WebhookSigner::class) : null,
            webhookTransport: $app->bound(WebhookHttpTransport::class) ? $app->make(WebhookHttpTransport::class) : null,
            tenantResolver: $app->bound(TenantContextResolver::class) ? $app->make(TenantContextResolver::class) : null,
            scopeFactory: $app->bound(DataScopeFactory::class) ? $app->make(DataScopeFactory::class) : null,
            workScopeRunner: $app->bound(WorkScopeRunner::class) ? $app->make(WorkScopeRunner::class) : null,
            workAuth: class_exists(WorkAuthentication::class) ? $app->make(WorkAuthentication::class) : null,
            staffLookup: $app->bound(StaffPrincipalLookup::class) ? $app->make(StaffPrincipalLookup::class) : null,
        ));
        $this->app->bind(ReceiveSubmission::class, static fn (Application $app): ReceiveSubmission => new ReceiveSubmission(
            submit: $app->make(SubmitFormOperation::class),
            forms: $app->make(FormsRepository::class),
        ));
        $this->app->bind(ContactFormController::class, static fn (Application $app): ContactFormController => new ContactFormController(
            receiver: $app->make(ReceiveSubmission::class),
        ));
        $this->app->bind(FormManager::class);

        $this->app->singleton('forms.retention.wakeup_definition', static fn (): WakeupHandlerDefinition => RetentionPruner::handlerDefinition());
        $this->app->tag('forms.retention.wakeup_definition', WakeupHandlerDefinition::TAG);

        $this->app->afterResolving(PublicBlockPresenterRegistry::class, static function (PublicBlockPresenterRegistry $registry, Application $app): void {
            $registry->registerForType('forms.contact', $app->make(PresentForm::class));
        });

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->installFeature('forms');
                $registry->register(FormsPanelContribution::contribution());
            });
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'forms');

        if ($this->app->bound('router')) {
            Route::post('api/v1/forms/{handle}/submit', SubmitFormController::class)
                ->middleware(SiteRoutes::DELIVERY)
                ->name('forms.api.submit');
            Route::post('forms/contact/{token}', ContactFormController::class)
                ->middleware(SiteRoutes::VISITOR)
                ->name('forms.contact.submit');
        }
    }
}
