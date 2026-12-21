<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\Sites\Context\{PublicAction, PublicExecution, SiteExecution};
use FlexCMS\Sites\{Denied, ResolveSite, SiteInput, Viewer};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MediaRoutes
{
    public function sources(Request $request): Response
    {
        return $this->editorial($request, function ($site, $viewer) use ($request) {
            $after = $request->input('after');
            if ($after !== null && !is_string($after)) { throw new Denied('cursor', 422); }
            $page = app(SourceLibrary::class)->page($site, $viewer, $after);
            $headers = ['Cache-Control' => 'private, no-store'];
            if ($page['next'] !== null) { $headers['X-Media-Next'] = $page['next']; }
            return response()->json($page['items'], 200, $headers);
        }, ['after']);
    }

    public function thumbnail(Request $request, string $source): Response
    {
        return $this->editorial($request, function ($site, $viewer) use ($source) {
            $bytes = app(SourceLibrary::class)->thumbnail($site, $viewer, $source);
            return response($bytes, 200, ['Content-Type' => getimagesizefromstring($bytes)['mime'],
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    private function editorial(Request $request, \Closure $work, array $allowedInput = []): Response
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            if (auth()->guest()) { throw new Denied('guest', 401); }
            $viewer = Viewer::authenticated($site);
            return app(SiteExecution::class)->run($site, $viewer, function () use ($site, $viewer, $request, $work, $allowedInput) {
                Access::staff($site, $viewer, 'write');
                if (array_diff(array_keys($request->all()), $allowedInput) !== []) { throw new Denied('input', 422); }
                return $work($site, $viewer);
            });
        } catch (Denied $failure) {
            return response()->json(['error' => $failure->getMessage()], $failure->getCode(), ['Cache-Control' => 'private, no-store']);
        }
    }

    public function store(Request $request): Response
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            if (auth()->guest()) {
                throw new Denied('guest', 401);
            }
            $viewer = Viewer::authenticated($site);
            return app(SiteExecution::class)->run($site, $viewer, function () use ($site, $viewer, $request) {
                Access::staff($site, $viewer, 'write');
                $input = $request->all();
                ksort($input);
                if (array_keys($input) !== ['file', 'purpose', 'uploadId'] || !$request->hasFile('file')
                    || !is_string($input['uploadId']) || !is_string($input['purpose'])) {
                    throw new Denied('upload', 422);
                }
                $file = $request->file('file');
                if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid() || $file->getSize() > 5242880) {
                    throw new Denied('upload', 422);
                }
                $source = app(StoreSource::class)->handle($site, $viewer, new SourceUpload(
                    $input['uploadId'], $input['purpose'], $file->getClientOriginalName(), $file->get(),
                ));
                return response()->json($source, 201, ['Cache-Control' => 'private, no-store']);
            });
        } catch (Denied $failure) {
            logger()->notice('media.store.denied', ['site' => $site->siteId ?? null, 'reason' => $failure->getMessage()]);
            return response()->json(['error' => $failure->getMessage()], $failure->getCode(), ['Cache-Control' => 'private, no-store']);
        }
    }

    public function read(Request $request, string $grant, string $version): Response
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            $viewer = Viewer::guest();
            return app(PublicExecution::class)->run($site, $viewer, PublicAction::Read,
                function () use ($request, $site, $viewer, $grant, $version) {
                    $number = (int) substr($version, 1);
                    if ($version !== 'v'.$number) {
                        throw new Denied('hidden', 404);
                    }
                    $ref = new GrantRef($grant, $number);
                    if (!app()->bound(Contracts\ActiveGrantUses::class) || !app()->bound(Contracts\RestrictionJournal::class)) {
                        throw new Denied('unverified', 503);
                    }
                    $bytes = app(ReadGrantedImage::class)->handle($site, $viewer, $ref);
                    if ($request->all() !== []) {
                        throw new Denied('hidden', 404);
                    }
                    return response($bytes, 200, [
                        'Content-Type' => getimagesizefromstring($bytes)['mime'],
                        'Content-Length' => (string) strlen($bytes),
                        'Cache-Control' => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                });
        } catch (Denied $e) {
            $status = $e->getCode();
        } catch (\RuntimeException|\Illuminate\Contracts\Container\BindingResolutionException|\ErrorException) {
            $status = 503;
        }
        logger()->notice('media.read.denied', ['site' => $site->siteId ?? null, 'status' => $status]);
        return response('', $status, ['Cache-Control' => 'private, no-store']);
    }
}
