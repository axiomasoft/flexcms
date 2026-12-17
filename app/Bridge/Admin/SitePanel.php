<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use FlexCMS\Sites\{Denied, NodeOperation, ResolveSite, SiteInput, SiteScope, Viewer};

final class SitePanel
{
    public static function configure(Panel $panel): Panel
    {
        $extensions = base_path('packages/extensions/src/autoload.php');
        if (is_file($extensions)) {
            require_once $extensions;
            app()->register(\FlexCMS\Extensions\ExtensionsServiceProvider::class);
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
                Route::get('/', static fn () => view('sites::panel', [
                    'nodes' => app(NodeOperation::class)->index(app(SiteScope::class), app(Viewer::class)),
                ]))->name('home');
                if (app()->getProvider(\App\Bridge\Boot\StorefrontServiceProvider::class)) {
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
