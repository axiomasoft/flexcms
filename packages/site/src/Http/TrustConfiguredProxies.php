<?php

declare(strict_types=1);

namespace Flex\Site\Http;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Laravel reads the proxy list from trustedproxy.php but uses its own default
 * header mask. Bind both on the middleware instance so host policy is local.
 */
final class TrustConfiguredProxies extends TrustProxies
{
    public function __construct(TrustProxiesConfig $config)
    {
        $this->proxies = $config->proxies;
        $this->headers = $config->headers;
    }
}
