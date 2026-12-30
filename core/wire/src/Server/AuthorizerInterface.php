<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use FlexCMS\Kernel\Scope\ScopeContext;

interface AuthorizerInterface
{
    /**
     * Run from outer transaction level zero. Use the authorization provider's initialized read session and
     * the local signed entitlement snapshot. A denial must throw a safe WireError.
     * A synchronous Control Plane request is forbidden.
     */
    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot;
}
