<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Internal;

use Flex\Foundation\Modules\ModuleCompositionPolicy;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Definition\Enums\OperationAudience;
use Flex\Operations\Invocation\Contracts\EffectiveCapabilities;
use Flex\Operations\Invocation\Laravel\InvocationMetadataFactory;
use Flex\Operations\Invocation\Laravel\OperationContextResolver;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\Versioning\Contracts\ApiProfiles as ApiProfileFactory;
use Flex\Operations\Versioning\Data\EffectiveCapability;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/** Live capability view. Payload tenant, workspace and actor fields are ignored. */
#[Internal]
final readonly class CapabilityResolver implements EffectiveCapabilities
{
    public function __construct(
        private ModuleRegistry $modules,
        private ApiOptions $options,
        private ApiProfileFactory $profiles,
        private OperationContextResolver $contexts,
        private ClientScopeAuthorizer $clients,
        private OperationAuthorizer $authorizer,
        private ?ModuleCompositionPolicy $composition = null,
    ) {}

    public function fingerprint(): string
    {
        return $this->profiles->make()->fingerprint();
    }

    /** @return list<array{id: string, enabled: bool, reason: ?string, limits: array<string, int|string>}> */
    public function effective(Request $request): array
    {
        $metadata = InvocationMetadataFactory::fromRequest($request, $this->options->defaultMajor);
        $context = $this->contexts->resolve($request, $metadata);
        $profile = $this->profiles->make();
        $modules = [];
        $hidden = [];

        // A shared capability is visible only if every contributing operation
        // belongs to the public API and admits this exact caller and client.
        foreach ($profile->operations as $operation) {
            if ($operation->capabilities === []) {
                continue;
            }

            $invocation = OperationContextResolver::forOperation($context, $operation);
            if ($operation->audience !== OperationAudience::Public
                || ! $this->clients->allows($operation, $invocation)
                || ! $this->authorizer->allows($operation, $invocation)) {
                foreach ($operation->capabilities as $id) {
                    $hidden[$id] = true;
                }

                continue;
            }

            $modules[$operation->module] ??= $this->composition?->isAlwaysActive($operation->module) === true
                || $this->modules->isActive(name: $operation->module, ctx: $context->tenant());
        }

        $visible = [];
        foreach ($profile->capabilities as $capability) {
            if (! isset($hidden[$capability->id])) {
                $visible[] = $capability->id;
            }
        }

        return array_map(
            static fn (EffectiveCapability $row): array => $row->publicMap(),
            $this->profiles->effective(profile: $profile, moduleAvailable: $modules, knownIds: $visible),
        );
    }
}
