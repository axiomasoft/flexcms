<?php

declare(strict_types=1);

namespace Flex\Panels\Http\Middleware;

use Closure;
use Flex\Panels\Data\PanelSession;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolates admin panel sessions onto the dedicated staff session cookie (default `__Host-staff_sid`)
 * before `StartSession` executes, separating admin sessions from storefront customer cookies.
 */
final readonly class UsePanelSessionCookie
{
    public function __construct(
        private ConfigRepository $config,
        private PanelSession $session,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Save the live Laravel setting so nested middleware and persistent workers
        // regain the exact cookie name that was active on entry, even on failure.
        $previous = $this->config->get('session.cookie');
        $this->config->set('session.cookie', $this->session->cookieFor($request->isSecure()));

        try {
            return $next($request);
        } finally {
            $this->config->set('session.cookie', $previous);
        }
    }
}
