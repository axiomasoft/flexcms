<?php

declare(strict_types=1);

namespace Flex\Site\Http;

use Flex\Identity\Http\UseStaffGuard;
use Flex\Panels\Http\Middleware\UsePanelSessionCookie;

/**
 * Middleware every CMS route attaches so that its handler runs inside the site matched by the host.
 */
final class SiteRoutes
{
    /** Stateless delivery: site context, no session. */
    public const array DELIVERY = [TrustHostsMiddleware::class];

    /** Visitor routes that need a session and CSRF protection. */
    public const array VISITOR = [TrustHostsMiddleware::class, 'web'];

    /** Routes used by staff signed in to the admin panel: its session cookie and its guard. */
    public const array STAFF = [TrustHostsMiddleware::class, UsePanelSessionCookie::class, 'web', UseStaffGuard::class];
}
