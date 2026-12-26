<?php

declare(strict_types=1);

namespace Tests\Support;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Invocation\Contracts\OperationHandler;
use CoreX\Invocation\Contracts\RequestContext;
use CoreX\Operations\Invocation\Contracts\ClientRequestContext;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\Request;

final class CoreXPointHandler implements OperationHandler
{
    private ?SiteScope $resolvedSite = null;

    public function __construct(
        private readonly Request $request,
        private readonly ListPickupPoints $read,
        private readonly array $pageBySite,
    ) {}

    public function resolvedSite(): ?SiteScope
    {
        return $this->resolvedSite;
    }

    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        $this->resolvedSite = null;
        if (! $context instanceof ClientRequestContext || $context->clientId() !== 'editor-client'
            || $context->clientId() !== $this->request->attributes->get('corex.client_id')) {
            throw new Denied('authentication_required', 401);
        }
        $principal = $context->principal();
        $meta = $context->metadata();
        if (! $principal instanceof SiteUser || $principal !== auth()->user()
            || $context->tenant() != app(TenantContextResolver::class)->current()
            || $meta->version !== 'v1' || $meta->method !== $this->request->method()) {
            throw new Denied;
        }
        $scope = app(ResolveSite::class)->handle(SiteInput::http($this->request));
        $this->resolvedSite = $scope;
        $viewer = Viewer::authenticated($scope);

        return app(SiteExecution::class)->run($scope, $viewer, function () use ($scope, $viewer, $meta, $input, $parameters) {
            if ($meta->method === 'GET' && $meta->operationId === 'points.read') {
                // Direct CoreX calls may supply the selection without an HTTP query.
                $query = $this->request->server->get('QUERY_STRING', '');
                if ($this->request->getContent() !== '' || str_contains($query, '&')
                    || ($query !== '' && urldecode(explode('=', $query, 2)[0]) !== 'ids')) {
                    throw new Denied('invalid_input', 422);
                }

                return $this->read->handle($scope, $viewer, PointSelection::validated($input, $parameters))->project();
            }
            if ($meta->method === 'PATCH' && $meta->operationId === 'draft.patch') {
                if ($this->request->query->count() !== 0) {
                    throw new Denied('invalid_input', 422);
                }

                return ['version' => DraftPatch::validated($input, $parameters)
                    ->apply($scope, $viewer, $this->pageBySite[$scope->siteId] ?? throw new Denied('hidden', 404))];
            }
            throw new Denied;
        });
    }
}
