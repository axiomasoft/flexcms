<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use CoreX\Context\Exceptions\ScopeAuthorityUnavailable;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Exceptions\ScopeStale;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

final class SiteRoutes
{
    public static function register(): void
    {
        app('view')->addNamespace('sites', __DIR__.'/views');
        Livewire::component('sites.edit', EditNode::class);
        app(ExceptionHandler::class)->reportable(static fn (Denied|ScopeContextMismatch|ScopeAuthorityUnavailable|ScopeStale $error): bool => false);
        app(ExceptionHandler::class)->renderable(static function (Denied|ScopeContextMismatch|ScopeAuthorityUnavailable|ScopeStale $error) {
            logger()->notice('sites.http.denied');
            $code = $error instanceof Denied ? $error->getCode() : 403;

            return response()->json(['error' => $code === 404 ? 'hidden' : 'forbidden'], $code, ['Cache-Control' => 'private, no-store']);
        });
        Route::get('pages/{slug}', [self::class, 'published']);
        Route::get('api/pages/{slug}', [self::class, 'published']);
        Route::middleware('web')->get('api/preview/{id}', [self::class, 'preview']);
    }

    public function published(Request $request, string $slug): Response|JsonResponse
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http($request));
        if ($request->all() !== []) {
            throw new Denied('hidden', 404);
        }
        $viewer = Viewer::guest();
        $dto = app(PublicExecution::class)->run($site, $viewer, PublicAction::Read,
            fn () => app(NodeOperation::class)->published($site, $viewer, $slug));

        return $request->is('api/*') ? response()->json($dto) : response()->view('sites::page', $dto);
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http($request));
        if ($request->all() !== []) {
            throw new Denied;
        }
        $dto = app(RequireSite::class)->run($site, fn () => app(NodeOperation::class)->preview($site, Viewer::authenticated($site), $id));

        return response()->json($dto, 200, ['Cache-Control' => 'private, no-store']);
    }
}
