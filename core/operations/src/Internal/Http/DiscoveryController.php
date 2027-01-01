<?php

declare(strict_types=1);

namespace Flex\Operations\Internal\Http;

use Flex\Operations\Definition\Enums\DiscoveryMode;
use Flex\Operations\Invocation\Contracts\EffectiveCapabilities;
use Flex\Operations\Invocation\Laravel\InvocationMetadataFactory;
use Flex\Operations\Invocation\Laravel\OperationContextResolver;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\OpenApi\Contracts\OpenApiDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/** @internal HTTP projection of the compiled API profile. */
#[Internal]
final readonly class DiscoveryController
{
    public function __construct(
        private ApiOptions $options,
        private EffectiveCapabilities $capabilities,
        private OpenApiDocuments $openApi,
        private OperationContextResolver $contexts,
    ) {}

    public function root(Request $request): JsonResponse
    {
        $this->admitDiscovery($request);
        $version = $this->options->defaultMajor;
        $base = $this->options->publicBaseUri();

        return new JsonResponse([
            'build' => $this->options->build,
            'default_major' => $version,
            'links' => [
                'capabilities' => $base.'/capabilities',
                'openapi' => $base.'/openapi.json',
            ],
            'product' => $this->options->product,
            'versions' => array_map(
                static fn ($row) => $row->toArray(),
                $this->options->versions,
            ),
        ]);
    }

    public function capabilities(Request $request): JsonResponse
    {
        return new JsonResponse([
            'capabilities' => $this->capabilities->effective($request),
            'profile' => $this->capabilities->fingerprint(),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function openapi(Request $request): JsonResponse
    {
        $this->admitDiscovery($request);

        return new JsonResponse($this->openApi->publicDocument(
            version: $this->options->defaultMajor,
            serverUrl: $this->options->publicBaseUri(),
        ));
    }

    private function admitDiscovery(Request $request): void
    {
        // Authentication can narrow who sees the public document. It never
        // changes its audience or turns the URL into an admin endpoint.
        if ($this->options->discovery === DiscoveryMode::Authenticated) {
            $this->contexts->resolve($request, InvocationMetadataFactory::fromRequest($request, $this->options->defaultMajor));
        }
    }
}
