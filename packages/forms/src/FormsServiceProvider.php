<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use CoreX\Messaging\Contracts\Outbox;
use CoreX\Notifications\Inbox\Contracts\NotificationCenter;
use CoreX\Panels\Registry\PanelContributionRegistry;
use CoreX\Scheduling\Data\WakeupHandlerDefinition;
use CoreX\Webhooks\Contracts\WebhookHttpTransport;
use CoreX\Webhooks\Contracts\WebhookSigner;
use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Forms\Http\ContactFormController;
use FlexCMS\Forms\Http\SubmitFormController;
use FlexCMS\Forms\Operations\SubmitFormOperation;
use FlexCMS\Forms\Retention\RetentionPruner;
use FlexCMS\Publication\PublicBlockPresenterRegistry;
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
        $this->app->singleton(Inbox::class);
        $this->app->singleton(RetentionPruner::class, static fn (Application $app): RetentionPruner => new RetentionPruner(
            forms: $app->make(FormsRepository::class),
            clock: $app->bound(ClockInterface::class) ? $app->make(ClockInterface::class) : null,
        ));
        $this->app->singleton(SubmitFormOperation::class, static fn (Application $app): SubmitFormOperation => new SubmitFormOperation(
            forms: $app->make(FormsRepository::class),
            notifications: $app->bound(NotificationCenter::class) ? $app->make(NotificationCenter::class) : null,
            webhookSigner: $app->bound(WebhookSigner::class) ? $app->make(WebhookSigner::class) : null,
            webhookTransport: $app->bound(WebhookHttpTransport::class) ? $app->make(WebhookHttpTransport::class) : null,
            clock: $app->bound(ClockInterface::class) ? $app->make(ClockInterface::class) : null,
            outbox: $app->bound(Outbox::class) ? $app->make(Outbox::class) : null,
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
                $registry->register(FormsPanelContribution::contribution());
            });
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'forms');

        if ($this->app->bound('router')) {
            Route::post('api/v1/forms/{handle}/submit', SubmitFormController::class)
                ->name('forms.api.submit');
            Route::post('forms/contact/{token}', ContactFormController::class)
                ->middleware('web')
                ->name('forms.contact.submit');
        }
    }
}
