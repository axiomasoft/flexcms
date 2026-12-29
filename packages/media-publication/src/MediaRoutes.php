<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MediaRoutes
{
    private const int STREAM_CHUNK_BYTES = 65536;

    public function sources(Request $request): Response
    {
        return $this->editorial($request, function (SiteScope $site, Viewer $viewer) use ($request): Response {
            $after = $request->input('after');
            if ($after !== null && ! is_string($after)) {
                throw new Denied('cursor', 422);
            }
            $page = app(SourceLibrary::class)->page($site, $viewer, $after);
            $headers = ['Cache-Control' => 'private, no-store'];
            if ($page['next'] !== null) {
                $headers['X-Media-Next'] = $page['next'];
            }

            return response()->json($page['items'], 200, $headers);
        }, ['after']);
    }

    public function thumbnail(Request $request, string $source): Response
    {
        return $this->editorial($request, function (SiteScope $site, Viewer $viewer) use ($source): Response {
            $bytes = app(SourceLibrary::class)->thumbnail($site, $viewer, $source);
            $mime = str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? 'image/png' : 'image/jpeg';

            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /**
     * @param  \Closure(SiteScope, Viewer): Response  $work
     * @param  list<string>  $allowedInput
     */
    private function editorial(Request $request, \Closure $work, array $allowedInput = []): Response
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            if (Auth::guest()) {
                throw new Denied('guest', 401);
            }
            $viewer = Viewer::authenticated($site);

            return app(SiteExecution::class)->run($site, $viewer, function () use ($site, $viewer, $request, $work, $allowedInput): Response {
                Access::staff($site, $viewer, 'write');
                if (array_diff(array_keys($request->all()), $allowedInput) !== []) {
                    throw new Denied('input', 422);
                }

                return $work($site, $viewer);
            });
        } catch (Denied $failure) {
            return response()->json(['error' => $failure->getMessage()], $failure->getCode(), ['Cache-Control' => 'private, no-store']);
        }
    }

    public function store(Request $request): Response
    {
        $resolvedSiteId = null;
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            $resolvedSiteId = $site->siteId;
            if (Auth::guest()) {
                throw new Denied('guest', 401);
            }
            $viewer = Viewer::authenticated($site);

            return app(SiteExecution::class)->run($site, $viewer, function () use ($site, $viewer, $request): Response {
                Access::staff($site, $viewer, 'write');
                $input = $request->all();
                ksort($input);
                if (array_keys($input) !== ['file', 'purpose', 'uploadId'] || ! $request->hasFile('file')
                    || ! is_string($input['uploadId']) || ! is_string($input['purpose'])) {
                    throw new Denied('upload', 422);
                }
                $file = $request->file('file');
                if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > 5242880) {
                    throw new Denied('upload', 422);
                }
                $bytes = $file->get();
                if (! is_string($bytes)) {
                    throw new Denied('upload', 422);
                }
                $source = app(StoreSource::class)->handle($site, $viewer, new SourceUpload(
                    $input['uploadId'], $input['purpose'], $file->getClientOriginalName(), $bytes,
                ));

                return response()->json($source, 201, ['Cache-Control' => 'private, no-store']);
            });
        } catch (Denied $failure) {
            logger()->notice('media.store.denied', ['site' => $resolvedSiteId, 'reason' => $failure->getMessage()]);

            return response()->json(['error' => $failure->getMessage()], $failure->getCode(), ['Cache-Control' => 'private, no-store']);
        }
    }

    public function read(Request $request, string $grant, string $version): Response
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::http($request));
            $viewer = Viewer::guest();

            return app(PublicExecution::class)->run($site, $viewer, PublicAction::Read,
                function () use ($request, $site, $viewer, $grant, $version): StreamedResponse {
                    if ($request->all() !== []) {
                        throw new Denied('hidden', 404);
                    }
                    $number = (int) substr($version, 1);
                    if ($version !== 'v'.$number) {
                        throw new Denied('hidden', 404);
                    }
                    $ref = new GrantRef($grant, $number);
                    if (! app()->bound(Contracts\ActiveGrantUses::class) || ! app()->bound(Contracts\RestrictionJournal::class)) {
                        throw new Denied('unverified', 503);
                    }
                    $opened = app(ReadGrantedImage::class)->stream($site, $viewer, $ref);
                    $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
                    if ($ifNoneMatch !== '' && hash_equals(trim($opened['etag']), $ifNoneMatch)) {
                        fclose($opened['stream']);

                        return new StreamedResponse(
                            static function (): void {},
                            304,
                            [
                                'ETag' => $opened['etag'],
                                'Cache-Control' => 'private, no-store',
                                'X-Content-Type-Options' => 'nosniff',
                            ],
                        );
                    }
                    $stream = $opened['stream'];

                    return new StreamedResponse(
                        static function () use ($stream, $opened): void {
                            $hasher = hash_init('sha256');
                            $sent = 0;
                            try {
                                while (! feof($stream)) {
                                    $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                                    if ($chunk === false) {
                                        break;
                                    }
                                    $len = strlen($chunk);
                                    if ($len === 0) {
                                        continue;
                                    }
                                    $sent += $len;
                                    if ($sent > ReadGrantedImage::MAX_BYTES) {
                                        break;
                                    }
                                    hash_update($hasher, $chunk);
                                    echo $chunk;
                                }
                                if ($sent !== $opened['sizeBytes'] || ! hash_equals($opened['sha256'], hash_final($hasher))) {
                                    logger()->warning('media.stream.integrity_mismatch', [
                                        'grant' => $opened['grantId'],
                                        'version' => $opened['version'],
                                    ]);
                                }
                            } finally {
                                fclose($stream);
                            }
                        },
                        200,
                        [
                            'Content-Type' => $opened['mimeType'],
                            'Content-Length' => (string) $opened['sizeBytes'],
                            'ETag' => $opened['etag'],
                            'Cache-Control' => 'private, no-store',
                            'X-Content-Type-Options' => 'nosniff',
                        ],
                    );
                });
        } catch (Denied $e) {
            $status = $e->getCode();
        } catch (\RuntimeException|BindingResolutionException|\ErrorException) {
            $status = 503;
        }
        logger()->notice('media.read.denied', ['site' => $site->siteId ?? null, 'status' => $status]);

        return response('', $status, ['Cache-Control' => 'private, no-store']);
    }
}
