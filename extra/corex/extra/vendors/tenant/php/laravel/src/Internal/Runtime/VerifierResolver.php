<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Illuminate\Contracts\Container\Container as ContainerContract;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;

/** @internal Resolves and adapts runtime binding and connection verifiers from the container. */
#[Internal]
final class VerifierResolver
{
    public static function runtimeVerifier(ContainerContract $app): BindingVerifier
    {
        $contract = match (true) {
            $app->bound(RuntimeConnectionVerifier::class) => RuntimeConnectionVerifier::class,
            $app->bound(RuntimeBindingVerifier::class) => RuntimeBindingVerifier::class,
            default => BindingVerifier::class,
        };
        $verifier = FrameworkConfig::service($app, $contract, $contract);

        if ($verifier instanceof ManagementBindingVerifier) {
            throw new TenantFailure('unsupported_capability');
        }

        if (! $verifier instanceof RuntimeBindingVerifier) {
            return $verifier;
        }

        if (! $app->bound(FacetAccessFactory::class)) {
            if ($verifier instanceof RuntimeConnectionVerifier) {
                return $verifier;
            }
            throw new TenantFailure('unsupported_capability');
        }

        $accessFactory = FrameworkConfig::service($app, FacetAccessFactory::class, FacetAccessFactory::class);

        if ($verifier instanceof RuntimeConnectionVerifier) {
            return new AdaptingConnectionVerifier($verifier, $accessFactory);
        }

        return new AdaptingBindingVerifier($verifier, $accessFactory);
    }

    public static function connectionVerifier(ContainerContract $app): RuntimeConnectionVerifier
    {
        $verifier = self::runtimeVerifier($app);
        if (! $verifier instanceof RuntimeConnectionVerifier) {
            throw new TenantFailure('unsupported_capability');
        }

        return $verifier;
    }

    public static function adaptVerificationInput(BindingVerificationInput $input, FacetAccessFactory $accessFactory): BindingVerificationInput
    {
        if (! $input->access instanceof ResourceDescriptor) {
            return $input;
        }

        try {
            $access = $accessFactory->fromRoute($input->access->route, $input->access->options);
        } catch (InvalidArgumentException $exception) {
            throw new TenantFailure('facility_configuration', [$exception]);
        }

        return new BindingVerificationInput($input->expected, $access);
    }
}
