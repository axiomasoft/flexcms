<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Publication\PublicBlockPresenterRegistry;
use FlexCMS\Sites\Context\{PublicAction, PublicExecution};
use FlexCMS\Sites\Contracts\PublicFormSubmissionGate;
use FlexCMS\Sites\{Denied, ResolveSite, SiteInput, Viewer};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
        $this->app->singleton(PresentForm::class);
        $this->app->afterResolving(PublicBlockPresenterRegistry::class, static function (PublicBlockPresenterRegistry $registry, $app): void {
            $registry->registerForType('forms.contact', $app->make(PresentForm::class));
        });
        $this->app->singleton(PublicFormSubmissionGate::class, static fn (): PublicFormSubmissionGate => new class implements PublicFormSubmissionGate {
            public function allowsSubmissions(): bool
            {
                return true;
            }
        });
        if (class_exists(\FlexCMS\Sites\Capabilities\SiteCapabilities::class)) {
            $this->app->afterResolving(\FlexCMS\Sites\Capabilities\SiteCapabilities::class, static function (\FlexCMS\Sites\Capabilities\SiteCapabilities $capabilities): void {
                $capabilities->enable('forms');
            });
        }
        if (interface_exists(\FlexCMS\Sites\Contracts\ModulePermissionContributor::class)) {
            $this->app->singleton('forms.permission_contributor', static fn (): \FlexCMS\Sites\Contracts\ModulePermissionContributor => new class implements \FlexCMS\Sites\Contracts\ModulePermissionContributor {
                public function modulePermissions(): array
                {
                    return ['inbox'];
                }
            });
            $this->app->tag('forms.permission_contributor', \FlexCMS\Sites\Contracts\ModulePermissionContributor::class);
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'forms');
        Route::middleware(['web', 'flexcms.admin.site'])->prefix('admin')->group(static function () {
            Route::get('inbox', static fn (Inbox $inbox) => response()->view('forms::inbox',
                ['messages' => $inbox->index()], 200, ['Cache-Control' => 'private, no-store']));
            Route::post('inbox/{receipt}/delete', static function (string $receipt, Inbox $inbox) {
                $inbox->delete($receipt);
                return redirect('/admin/inbox');
            });
        });
        // ReceiveSubmission verifies the session CSRF token after domain/action/version/size/rate checks.
        // Keep the same protection in console HTTP tests, where Laravel normally skips CSRF validation.
        Route::post('forms/contact/{permit}', static function (Request $request, string $permit) {
            try {
                $site = app(ResolveSite::class)->handle(SiteInput::http($request));
                return app(PublicExecution::class)->run($site, Viewer::guest(), PublicAction::SubmitForm, function () use ($request, $site, $permit) {
                    // Admission precedes bounded body access. Never materialize an unbounded request body.
                    $bytes = (int) $request->header('Content-Length', 0);
                    $receipt = app(ReceiveSubmission::class)->handle($site, $permit, $bytes,
                        static fn (int $limit) => stream_get_contents($request->getContent(true), $limit));
                    return response()->view('forms::receipt', $receipt, 200, ['Cache-Control' => 'private, no-store']);
                });
            } catch (Denied $e) {
                return response('Сообщение не принято', $e->getCode(), ['Cache-Control' => 'private, no-store']);
            }
        })->middleware('web')->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
    }
}
