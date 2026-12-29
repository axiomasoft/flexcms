<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * Integer page size in `1..configured max`. Zero, negatives, floats, arrays and
 * numeric strings with leading zeros are rejected, never coerced.
 */
#[Internal]
final class PaginationQuery
{
    public static function limit(Request $request, ?Space $space = null): ?int
    {
        if (! $request->exists('limit')) {
            return null;
        }

        $limit = $request->input('limit');
        $max = self::limitsFor($request, $space)->maxLimit;

        if (is_int($limit)) {
            if ($limit < 1 || $limit > $max) {
                HttpError::validation(['limit' => ["The limit must be an integer in 1..{$max}."]]);
            }

            return $limit;
        }

        if (is_string($limit) && preg_match('/^[1-9]\d*$/D', $limit) === 1) {
            $value = filter_var($limit, FILTER_VALIDATE_INT);

            if ($value === false || $value > $max) {
                HttpError::validation(['limit' => ["The limit must be an integer in 1..{$max}."]]);
            }

            return $value;
        }

        HttpError::validation(['limit' => ["The limit must be an integer in 1..{$max}."]]);
    }

    public static function defaultLimit(Request $request, ?Space $space = null): int
    {
        return self::limitsFor($request, $space)->defaultLimit;
    }

    public static function limitsFor(?Request $request = null, ?Space $space = null): PaginationLimits
    {
        $container = Container::getInstance();
        $base = $container->make(PaginationLimits::class);

        if (! $space instanceof Space && $request instanceof Request
            && $container->bound(SpaceSelector::class) && $container->bound(SpaceRegistry::class)) {
            $spaceId = $container->make(SpaceSelector::class)->select($request);
            $resolvedId = ($spaceId === null || $spaceId === '') ? 'default' : $spaceId;
            $spaces = $container->make(SpaceRegistry::class);

            if ($spaces->has($resolvedId)) {
                $space = $spaces->get($resolvedId);
            }
        }

        return self::limitsForSpace($base, $space);
    }

    public static function limitsForSpace(PaginationLimits $base, ?Space $space): PaginationLimits
    {
        if (! $space instanceof Space) {
            return $base;
        }

        $defaultOverride = $space->settingValue('pagination.default_limit');
        $maxOverride = $space->settingValue('pagination.max_limit');

        if ($defaultOverride === null && $maxOverride === null) {
            return $base;
        }

        $max = is_int($maxOverride) ? $maxOverride : $base->maxLimit;
        $default = is_int($defaultOverride) ? $defaultOverride : min($base->defaultLimit, $max);

        return new PaginationLimits($default, $max);
    }

    public static function cursor(Request $request, string $scope): ?string
    {
        if (! $request->exists('cursor')) {
            return null;
        }

        $cursor = $request->input('cursor');

        if ($cursor === null || $cursor === '') {
            return null;
        }

        if (! is_string($cursor)) {
            HttpError::validation(['cursor' => ['The cursor must be an opaque string.']]);
        }

        return HistoryCursor::unwrap($cursor, $scope);
    }

    public static function bindScope(Request $request, string $scope): void
    {
        $request->attributes->set('chatom_cursor_scope', $scope);
    }
}
