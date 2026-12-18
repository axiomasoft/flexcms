<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use FlexCMS\Sites\Installation\UpgradeFirstAdmin;
use FlexCMS\Sites\{Denied, Editors, NodeOperation, ResolveSite, SiteInput, SiteScope, Viewer};

final class SitePanel
{
    public static function configure(Panel $panel): Panel
    {
        if (isset(app(\App\Bridge\Boot\ProfileBootPlan::class)->schemaModules['flexcms/content'])
            && app()->getProvider(\FlexCMS\Content\ContentServiceProvider::class) === null) {
            require_once base_path('packages/content/src/autoload.php');
            app()->register(\FlexCMS\Content\ContentServiceProvider::class);
        }
        app()->bind(\FlexCMS\Content\Editing\PageMetadataInput::class, static function () {
            require_once dirname((new \ReflectionClass(\FlexCMS\Content\Editing\PageMetadataInput::class))->getFileName(), 4).'/publication/src/autoload.php';
            return new \FlexCMS\Content\Editing\PageMetadataInput(static function (string $slug): string {
                try {
                    return \FlexCMS\Publication\Routes\CompileRoutes::normalizeCmsSegment($slug);
                } catch (\FlexCMS\Publication\Exceptions\PublicationException $error) {
                    throw new \FlexCMS\Content\Exceptions\ContentException('invalid_slug', 422, $error->getMessage());
                }
            });
        });
        $extensions = base_path('packages/extensions/src/autoload.php');
        if (is_file($extensions)) {
            require_once $extensions;
            app()->register(\FlexCMS\Extensions\ExtensionsServiceProvider::class);
        }
        if (isset(app(\App\Bridge\Boot\ProfileBootPlan::class)->schemaModules['flexcms/forms'])
            && app()->getProvider(\FlexCMS\Forms\FormsServiceProvider::class) === null) {
            require_once base_path('packages/forms/src/autoload.php');
            app()->register(\FlexCMS\Forms\FormsServiceProvider::class);
        }
        return $panel->middleware(['web'])->authMiddleware([RequireSite::class])
            ->routes(static function () {
                Route::get('login', static function (Request $request) {
                    app(ResolveSite::class)->handle(SiteInput::http($request));
                    return view('sites::login');
                })->name('auth.login');
                Route::post('login', static function (Request $request) {
                    app(ResolveSite::class)->handle(SiteInput::http($request));
                    $credentials = $request->except('_token');
                    if (!auth()->attempt($credentials)) {
                        throw new Denied('credentials');
                    }
                    $request->session()->regenerate();
                    return redirect('/admin');
                })->middleware('throttle:5,1');
            })
            ->authenticatedRoutes(static function () {
                Route::get('/', static function (Request $request) {
                    $scope = app(SiteScope::class);
                    $viewer = app(Viewer::class);
                    $data = ['nodes' => app(NodeOperation::class)->index($scope, $viewer)];
                    if (app()->getProvider(\FlexCMS\Content\ContentServiceProvider::class)) {
                        $published = [];
                        $publishedPaths = [];
                        if (isset(app(\App\Bridge\Boot\ProfileBootPlan::class)->schemaModules['flexcms/publication'])) {
                            $owner = app(\FlexCMS\Publication\Internal\GenerationRows::class);
                            $head = $owner->head($scope);
                            $manifest = $head->generation === null ? null : $owner->load($scope, $head);
                            $published = $manifest?->nodes ?? [];
                            foreach ($manifest?->routes ?? [] as $route) {
                                if ($route->owner === 'cms.content' && $route->kind === 'canonical'
                                    && $route->generation === $manifest->generation && $route->siteId === $scope->siteId) {
                                    $publishedPaths[$route->target][$route->locale] = $route->normalizedPath;
                                }
                            }
                        }
                        $title = is_string($request->query('title')) ? $request->query('title') : '';
                        $status = is_string($request->query('status')) ? $request->query('status') : '';
                        $data += ['pages' => app(\FlexCMS\Content\PageWorkspace::class)->index($scope, $viewer, $title, $status, $published, $publishedPaths),
                            'pageTitle' => $title, 'pageStatus' => $status, 'pageLocale' => $scope->locale,
                            'canCreatePage' => app(\FlexCMS\Content\Internal\ContentAuthorizer::class)->can($scope, $viewer, 'write'),
                            'creationKey' => (string) \Illuminate\Support\Str::uuid()];
                    }
                    return response()->view('sites::panel', $data, 200, ['Cache-Control' => 'private, no-store']);
                })->name('home');
                Route::get('editors', static fn (Editors $editors) => response()->view('sites::editors',
                    ['members' => $editors->index()], 200, ['Cache-Control' => 'private, no-store']))->name('editors');
                Route::post('editors/upgrade', static function (UpgradeFirstAdmin $upgrade) {
                    $upgrade->handle();
                    return redirect('/admin');
                });
                Route::post('editors', static function (Request $request, Editors $editors) {
                    $editors->add(static fn () => array_diff_key($request->post(), ['_token' => true]));
                    return redirect('/admin/editors');
                });
                Route::post('editors/{subject}/revoke', static function (string $subject, Editors $editors) {
                    $editors->revoke($subject);
                    return redirect('/admin/editors');
                });
                if (app()->getProvider(\App\Bridge\Boot\StorefrontServiceProvider::class)) {
                    Route::get('catalog', [\FlexStore\Storefront\Filament\CatalogPage::class, 'index'])->name('catalog');
                    Route::post('catalog', [\FlexStore\Storefront\Filament\CatalogPage::class, 'submit']);
                    Route::get('orders', \FlexStore\Storefront\Filament\Orders\OrderListPage::class)->name('orders');
                }
                if (app()->getProvider(\FlexCMS\Extensions\ExtensionsServiceProvider::class)) {
                    Route::get('extensions', [\FlexCMS\Extensions\Filament\Purchases::class, 'index'])->name('extensions');
                    Route::post('extensions/{action}', [\FlexCMS\Extensions\Filament\Purchases::class, 'submit'])
                        ->whereIn('action', ['install', 'disable']);
                }
                Route::get('nodes/{id}', static fn (string $id) => view('sites::panel', ['editor' => Livewire::mount('sites.edit', ['id' => $id])]))->name('node');
            });
    }
}
