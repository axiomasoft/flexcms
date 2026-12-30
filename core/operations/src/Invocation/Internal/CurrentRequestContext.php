<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Internal;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Invocation\Contracts\RequestContextProvider;
use Illuminate\Contracts\Container\Container;
use Override;
use Packman\Attributes\Internal;

/** @internal Holds no request state; reads the active Laravel request on every call. */
#[Internal]
final readonly class CurrentRequestContext implements RequestContextProvider
{
    public function __construct(private Container $container) {}

    #[Override]
    public function current(): RequestContext
    {
        $request = $this->container->make('request');
        $context = $request->attributes->get(RequestContext::class);

        return $context instanceof RequestContext ? $context
            : throw new ApiError(errorCode: OperationsErrorCode::ContextRequired, status: 403, message: 'An API operation context is required.');
    }
}
