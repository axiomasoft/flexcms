<?php

declare(strict_types=1);

namespace Flex\Render;

use Flex\Foundation\Context\ExecutionContext;
use InvalidArgumentException;

/**
 * Lightweight site scope descriptor for Render until Sites (T03) is composed at host level.
 */
final readonly class SiteContext
{
    public function __construct(
        public string $siteId,
        public string $locale = 'ru',
        public string $installationId = 'i1',
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $this->siteId) !== 1) {
            throw new InvalidArgumentException("invalid_site_id:{$this->siteId}");
        }
    }

    public function key(): string
    {
        return "{$this->installationId}/{$this->siteId}/{$this->locale}";
    }

    public static function siteIdOf(object $scope): string
    {
        if ($scope instanceof self) {
            return $scope->siteId;
        }
        if ($scope instanceof ExecutionContext && $scope->scope->scopeType === 'site' && $scope->scope->scopeId !== '') {
            return $scope->scope->scopeId;
        }
        if (method_exists($scope, 'key')) {
            $key = $scope->key();
            if (is_object($key) && isset($key->siteId) && is_string($key->siteId)) {
                return $key->siteId;
            }
        }
        if (isset($scope->siteId) && is_string($scope->siteId)) {
            return $scope->siteId;
        }

        throw new InvalidArgumentException('invalid_site_scope');
    }
}
