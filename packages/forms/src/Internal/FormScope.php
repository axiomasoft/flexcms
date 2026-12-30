<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Internal;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Site\Data\SiteRef;

/**
 * Pure scope normalizer bridging CoreX ExecutionContext, FlexCMS SiteRef,
 * and legacy host scope objects without importing any legacy site namespace.
 */
final readonly class FormScope
{
    public function __construct(
        public string $installationId,
        public string $tenantId,
        public string $siteId,
        public string $locale = 'ru',
        public string $restoreEpoch = '',
    ) {}

    public static function from(object $scope): self
    {
        if ($scope instanceof self) {
            return $scope;
        }

        if ($scope instanceof ExecutionContext) {
            return new self(
                installationId: $scope->installationId,
                tenantId: $scope->tenantId,
                siteId: $scope->scope->scopeId,
                locale: $scope->locale,
                restoreEpoch: $scope->restoreEpoch,
            );
        }

        if ($scope instanceof SiteRef) {
            return new self(
                installationId: $scope->installationId,
                tenantId: $scope->siteId,
                siteId: $scope->siteId,
                locale: 'ru',
                restoreEpoch: str_repeat('0', 64),
            );
        }

        $vars = get_object_vars($scope);
        $installationId = self::str($vars, 'installationId', '');
        $siteId = self::str($vars, 'siteId', '');
        $tenantId = self::str($vars, 'accountId', '');
        if ($tenantId === '') {
            $tenantId = self::str($vars, 'tenantId', $siteId);
        }
        $restoreEpoch = '';
        $physical = $vars['physical'] ?? null;
        if (is_object($physical)) {
            $physVars = get_object_vars($physical);
            $restoreEpoch = self::str($physVars, 'restoreEpoch', '');
        } elseif (isset($vars['restoreEpoch']) && is_string($vars['restoreEpoch'])) {
            $restoreEpoch = $vars['restoreEpoch'];
        }

        return new self(
            installationId: $installationId,
            tenantId: $tenantId,
            siteId: $siteId,
            locale: self::str($vars, 'locale', 'ru'),
            restoreEpoch: $restoreEpoch !== '' ? $restoreEpoch : str_repeat('0', 64),
        );
    }

    /** @return array{installation_id: string, site_id: string} */
    public function columns(): array
    {
        return [
            'installation_id' => $this->installationId,
            'site_id' => $this->siteId,
        ];
    }

    /** @param array<mixed> $vars */
    private static function str(array $vars, string $key, string $default): string
    {
        $val = $vars[$key] ?? null;

        return is_string($val) ? $val : $default;
    }
}
