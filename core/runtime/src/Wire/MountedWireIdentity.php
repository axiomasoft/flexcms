<?php

declare(strict_types=1);

namespace Flex\Runtime\Wire;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Runtime\FileSecrets;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use RuntimeException;

/** The mounted worker grant supplies authorization epochs. Only the audience is chosen per request. */
final readonly class MountedWireIdentity
{
    public function __construct(
        private WireHeaderConfig $headers,
        private FileSecrets $secrets,
    ) {}

    public function forScope(ScopeContext $scope, string $peer): WireContext
    {
        if ($scope->binding === null || $scope->scopeId === null || ! UuidV7::isValid($scope->scopeId)) {
            throw new RuntimeException('An admitted physical scope is required to call Wire.');
        }

        $claims = json_decode($this->secrets->read('worker-'.$scope->scopeId.'.json'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($claims)) {
            throw new RuntimeException('Invalid mounted Wire identity payload.');
        }

        $claims['audience_cell'] = $peer;
        $context = WireContext::fromClaims($claims, $this->headers);
        if ($context->accountId !== $scope->accountId
            || $context->incarnation !== $scope->incarnation
            || $context->scopeId !== $scope->scopeId
            || $context->issuerCell !== $this->headers->localCell
            || $context->scopeMode->isSystem()
            || (! $scope->scopeMode->isSystem() && (
                $context->scopeMode !== $scope->scopeMode
                || $context->actorId !== $scope->actorId
                || $context->activeRoleId !== $scope->activeRoleId
                || $context->activeRoleSlug !== $scope->activeRoleSlug
            ))) {
            throw new RuntimeException('Mounted Wire identity is outside the job scope.');
        }

        return $context;
    }
}
