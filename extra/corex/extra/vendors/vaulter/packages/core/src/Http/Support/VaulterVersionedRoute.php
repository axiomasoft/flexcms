<?php

declare(strict_types=1);

namespace Vaulter\Http\Support;

use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * Recognizes the versioned v1 HTTP surface of both core (`vaulter.v1.*` / `api/vaulter/v1/*`)
 * and first-party satellite modules (`vaulter.<module>.v1.*` / `api/vaulter-<module>/v1/*`).
 */
#[Internal]
final class VaulterVersionedRoute
{
    public const string DEFAULT_PREFIX = 'api/vaulter';

    /** Matches `vaulter.v1.*` and `vaulter.<module>.v1.*` (e.g. `vaulter.slides.v1.show`, `vaulter.editor-pro.v1.jobs.show`). */
    private const string ROUTE_NAME_PATTERN = '/^vaulter\.(?:[a-z][a-z0-9-]*\.)?v1\./D';

    /** Matches `vaulter.v1.public-shares.*` and `vaulter.<module>.v1.public-shares.*`. */
    private const string PUBLIC_SHARE_ROUTE_PATTERN = '/^vaulter\.(?:[a-z][a-z0-9-]*\.)?v1\.public-shares\./D';

    /** Matches canonical satellite paths `api/vaulter-<module>/v1` and `api/vaulter-<module>/v1/*`. */
    private const string CANONICAL_SATELLITE_PATH_PATTERN = '#^api/vaulter-[a-z][a-z0-9-]*/v1(?:/|$)#D';

    /**
     * Whether a route name belongs to the versioned v1 surface (core or satellite).
     */
    public static function matchesRouteName(?string $name): bool
    {
        return $name !== null && $name !== '' && preg_match(self::ROUTE_NAME_PATTERN, $name) === 1;
    }

    /**
     * Whether a route name belongs to a versioned public-share endpoint (core or satellite).
     */
    public static function isPublicShareRouteName(?string $name): bool
    {
        return $name !== null && $name !== '' && preg_match(self::PUBLIC_SHARE_ROUTE_PATTERN, $name) === 1;
    }

    /**
     * Whether a request path sits under the canonical satellite prefix `api/vaulter-<module>/v1(/*)`.
     */
    public static function matchesCanonicalSatellitePath(Request $request): bool
    {
        return preg_match(self::CANONICAL_SATELLITE_PATH_PATTERN, ltrim($request->path(), '/')) === 1;
    }

    /**
     * Whether a request targets a versioned v1 route by matched route name or by a
     * configured core / satellite v1 URL prefix (used for unmatched 404/405 and pre-routing CORS).
     */
    public static function matches(Request $request, string $corePrefix = self::DEFAULT_PREFIX): bool
    {
        if (self::matchesRouteName($request->route()?->getName())) {
            return true;
        }

        return self::matchesPath($request, $corePrefix);
    }

    /**
     * Whether a request path sits under the configured core v1 prefix or a satellite v1 prefix.
     */
    public static function matchesPath(Request $request, string $corePrefix = self::DEFAULT_PREFIX): bool
    {
        $base = trim($corePrefix, '/');
        $versioned = $base === '' ? 'v1' : $base.'/v1';

        if ($request->is($versioned) || $request->is($versioned.'/*')) {
            return true;
        }

        $path = ltrim($request->path(), '/');

        if ($base !== '' && preg_match('#^'.preg_quote($base, '#').'-[a-z][a-z0-9-]*/v1(?:/|$)#D', $path) === 1) {
            return true;
        }

        return preg_match(self::CANONICAL_SATELLITE_PATH_PATTERN, $path) === 1;
    }
}
