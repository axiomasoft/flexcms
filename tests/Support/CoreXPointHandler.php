<?php

declare(strict_types=1);

namespace Tests\Support;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Invocation\Contracts\{OperationHandler, RequestContext};
use CoreX\Operations\Invocation\Contracts\ClientRequestContext;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\{Denied, ResolveSite, SiteInput, Viewer};
use Illuminate\Http\Request;

final readonly class CoreXPointHandler implements OperationHandler
{
    public function __construct(
        private Request $request,
        private ListPickupPoints $read,
        private array $pageBySite,
    ) {}

    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        if (!$context instanceof ClientRequestContext || $context->clientId() !== 'editor-client'
            || $context->clientId() !== $this->request->attributes->get('corex.client_id')) {
            throw new Denied('authentication_required', 401);
        }
        $principal = $context->principal();
        $meta = $context->metadata();
        if (!$principal instanceof SiteUser || $principal !== auth()->user()
            || $context->tenant() != app(TenantContextResolver::class)->current()
            || $meta->version !== 'v1' || $meta->method !== $this->request->method()) {
            throw new Denied();
        }
        $scope = app(ResolveSite::class)->handle(SiteInput::http($this->request));
        $viewer = Viewer::authenticated($scope);

        return app(SiteExecution::class)->run($scope, $viewer, function () use ($scope, $viewer, $meta, $input, $parameters) {
            return match ([$meta->method, $meta->operationId]) {
                ['GET', 'points.read'] => $this->read->handle($scope, $viewer, PointSelection::validated($input, $parameters))->project(),
                ['PATCH', 'draft.patch'] => ['version' => DraftPatch::validated($input, $parameters)
                    ->apply($scope, $viewer, $this->pageBySite[$scope->siteId] ?? throw new Denied('hidden', 404))],
                default => throw new Denied(),
            };
        });
    }
}
