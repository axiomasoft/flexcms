<?php

declare(strict_types=1);

namespace Tests\Support;

use CoreX\Context\Contracts\{Principal, TenantContextResolver};
use CoreX\Invocation\Contracts\RequestContext;
use CoreX\Invocation\Data\InvocationMetadata;
use CoreX\Operations\Authorization\Contracts\PrincipalResolver;
use CoreX\Operations\Errors\Exceptions\ApiError;
use CoreX\Operations\Invocation\Contracts\ContextResolver;
use CoreX\Operations\Invocation\Laravel\{AuthenticatedOperationContext, ResolvedContexts};
use FlexCMS\Sites\Context\{PublicAction, PublicExecution};
use FlexCMS\Sites\{Denied, ResolveSite, SiteInput, Viewer};
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final readonly class PointTransport
{
    public function __construct(private ListPickupPoints $read, private array $pageBySite) {}

    public function register(Router $router): void
    {
        $router->get('points', fn (Request $request) => $this->respond($request, 'public'));
        $router->get('cards', fn (Request $request) => $this->respond($request, 'blade'));
        $router->get('staff/points', fn (Request $request) => $this->respond($request, 'points.read'));
        $router->patch('staff/draft', fn (Request $request) => $this->respond($request, 'draft.patch'));
    }

    public static function context(Request $request, InvocationMetadata $metadata): RequestContext
    {
        $principal = new class implements PrincipalResolver {
            public function resolve(Request $request): ?Principal
            {
                return auth()->user();
            }
        };
        $tenant = new class implements ContextResolver {
            public function resolve(Request $request, Principal $principal, InvocationMetadata $metadata): RequestContext
            {
                return ResolvedContexts::make(app(TenantContextResolver::class)->current(), $principal, $metadata);
            }
        };
        return (new AuthenticatedOperationContext($principal, $tenant))->resolve($request, $metadata);
    }

    private function respond(Request $request, string $operation): Response
    {
        $id = (string) Str::uuid();
        try {
            if ($operation === 'public' || $operation === 'blade') {
                $site = app(ResolveSite::class)->handle(SiteInput::http($request));
                $guest = Viewer::guest();
                return app(PublicExecution::class)->run($site, $guest, PublicAction::Read,
                    function () use ($site, $guest, $request, $operation) {
                        $input = PointSelection::validated($this->selection($request));
                        $points = $this->read->handle($site, $guest, $input);
                        return $operation === 'blade'
                            ? response(view()->file(__DIR__.'/points.blade.php', compact('points'))->render())
                            : response()->json($points->project());
                    });
            }

            $meta = new InvocationMetadata($id, 'v1', $operation, $request->method());
            $context = self::context($request, $meta);
            $handler = new CoreXPointHandler($request, $this->read, $this->pageBySite);
            if ($operation === 'draft.patch' && $request->query->count() !== 0) {
                throw new Denied('invalid_input', 422);
            }
            $input = $operation === 'draft.patch' ? $request->all() : $this->selection($request);
            return response()->json($handler->handle($context, $input, []));
        } catch (ApiError $error) {
            if ($error->errorCode !== 'operations.authentication_required' || $error->status !== 401) {
                throw $error;
            }
            $status = $error->status;
        } catch (Denied $error) {
            $status = $error->getCode();
        }

        $code = match ($status) {
            401 => 'authentication_required', 403 => 'forbidden', 404 => 'hidden',
            409 => 'conflict', 422 => 'invalid_input', 503 => 'unavailable',
        };
        logger()->notice('points.denied', ['operation' => $operation, 'site' => $site->siteId ?? null,
            'version' => 'v1', 'reason' => $code, 'requestId' => $id]);
        return response()->json([
            'type' => 'urn:points:'.$code, 'title' => Response::$statusTexts[$status],
            'status' => $status, 'code' => $code, 'requestId' => $id,
        ], $status, ['Content-Type' => 'application/problem+json']);
    }

    private function selection(Request $request): array
    {
        // Inspect the wire form before PHP collapses repeated query keys.
        $query = $request->server->get('QUERY_STRING', '');
        if ($request->getContent() !== '' || str_contains($query, '&')
            || urldecode(explode('=', $query, 2)[0]) !== 'ids') {
            throw new Denied('invalid_input', 422);
        }
        return $request->all();
    }
}
