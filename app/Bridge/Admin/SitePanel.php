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
                Route::get('nodes/{id}', static fn (string $id) => view('sites::panel', ['editor' => Livewire::mount('sites.edit', ['id' => $id])]))->name('node');
            });
    }
}
