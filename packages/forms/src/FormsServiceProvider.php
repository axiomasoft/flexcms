<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Forms\Filament\FormsFilamentPlugin;
use FlexCMS\Forms\Internal\ActiveFormSubmissionGate;
use FlexCMS\Publication\PublicBlockPresenterRegistry;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Contracts\ModulePermissionContributor;
use FlexCMS\Sites\Contracts\PublicFormSubmissionGate;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
        if (class_exists(AdminPanelPluginRegistry::class)) {
            $this->app->afterResolving(AdminPanelPluginRegistry::class, static function (AdminPanelPluginRegistry $registry): void {
                $registry->register('admin', FormsFilamentPlugin::make());
            });
        }
        $this->app->singleton(PresentForm::class);
        $this->app->bind(FormManager::class);
        $this->app->afterResolving(PublicBlockPresenterRegistry::class, static function (PublicBlockPresenterRegistry $registry, Application $app): void {
            $registry->registerForType('forms.contact', $app->make(PresentForm::class));
        });
        $this->app->singleton(PublicFormSubmissionGate::class, ActiveFormSubmissionGate::class);
        if (class_exists(SiteCapabilities::class)) {
            $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities): void {
                $capabilities->enable('forms');
            });
        }
        if (interface_exists(ModulePermissionContributor::class)) {
            $this->app->singleton('forms.permission_contributor', static fn (): ModulePermissionContributor => new class implements ModulePermissionContributor
            {
                public function modulePermissions(): array
                {
                    return ['inbox'];
                }
            });
            $this->app->tag('forms.permission_contributor', ModulePermissionContributor::class);
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'forms');
        // ReceiveSubmission verifies the session CSRF token after domain/action/version/size/rate checks.
        // Keep the same protection in console HTTP tests, where Laravel normally skips CSRF validation.
        Route::post('forms/contact/{permit}', static function (Request $request, string $permit) {
            try {
                $site = app(ResolveSite::class)->handle(SiteInput::http($request));

                return app(PublicExecution::class)->run($site, Viewer::guest(), PublicAction::SubmitForm, function () use ($request, $site, $permit) {
                    // Admission precedes bounded body access. Never materialize an unbounded request body.
                    $bytes = (int) ($request->header('Content-Length') ?? '0');
                    $receipt = app(ReceiveSubmission::class)->handle($site, $permit, $bytes,
                        static fn (int $limit): string|false => stream_get_contents($request->getContent(true), $limit));

                    return response()->view('forms::receipt', $receipt, 200, ['Cache-Control' => 'private, no-store']);
                });
            } catch (Denied $e) {
                return response('Сообщение не принято', $e->getCode(), ['Cache-Control' => 'private, no-store']);
            }
        })->middleware('web')->withoutMiddleware(PreventRequestForgery::class);
    }
}
