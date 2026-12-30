<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolates admin panel sessions onto the dedicated staff session cookie (default `__Host-staff_sid`)
 * before `StartSession` executes, separating admin sessions from storefront customer cookies.
 */
final readonly class UsePanelSessionCookie
{
    public const string DEFAULT_COOKIE = '__Host-staff_sid';

    public function __construct(
        private ConfigRepository $config,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configured = $this->config->get('session.staff_cookie', self::DEFAULT_COOKIE);
        $cookieName = is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_COOKIE;

        // Avoid `__Host-` prefix on plain HTTP local/testing requests so browsers accept the cookie safely.
        if (! $request->isSecure() && str_starts_with($cookieName, '__Host-')) {
            $cookieName = substr($cookieName, strlen('__Host-'));
        }

        $previous = $this->config->get('session.cookie');
        $this->config->set('session.cookie', $cookieName);

        try {
            return $next($request);
        } finally {
            $this->config->set('session.cookie', $previous);
        }
    }
}
