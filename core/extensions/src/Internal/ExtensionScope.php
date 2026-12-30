<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Internal;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Pure scope normalizer bridging CoreX ExecutionContext, FlexCMS SiteRef,
 * and legacy host scope objects without importing any site namespace.
 */
final readonly class ExtensionScope
{
    public function __construct(
        public string $installationId,
        public string $tenantId,
        public string $siteId,
        public string $restoreEpoch,
        public string $locale = 'ru',
        public string $profile = 'cms',
        public string $scopeType = 'site',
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
                restoreEpoch: $scope->restoreEpoch,
                locale: $scope->locale,
                profile: self::resolveProfile(),
                scopeType: $scope->scope->scopeType,
            );
        }

        $vars = get_object_vars($scope);
        $installationId = self::stringValue($vars, 'installationId', '');
        $siteId = self::stringValue($vars, 'siteId', '');
        $tenantId = self::stringValue($vars, 'accountId', '');
        if ($tenantId === '') {
            $tenantId = self::stringValue($vars, 'tenantId', $siteId);
        }
        $scopeType = self::stringValue($vars, 'scopeType', 'site');
        if ($scopeType === '') {
            $scopeType = 'site';
        }
        $locale = self::stringValue($vars, 'locale', 'ru');
        if ($locale === '') {
            $locale = 'ru';
        }
        $restoreEpoch = str_repeat('0', 64);
        $physical = $vars['physical'] ?? null;
        if (is_object($physical)) {
            $physVars = get_object_vars($physical);
            $candidate = self::stringValue($physVars, 'restoreEpoch', '');
            if (preg_match('/\A[0-9a-f]{64}\z/D', $candidate) === 1) {
                $restoreEpoch = $candidate;
            }
        } else {
            $candidate = self::stringValue($vars, 'restoreEpoch', '');
            if (preg_match('/\A[0-9a-f]{64}\z/D', $candidate) === 1) {
                $restoreEpoch = $candidate;
            }
        }

        return new self(
            installationId: $installationId,
            tenantId: $tenantId,
            siteId: $siteId,
            restoreEpoch: $restoreEpoch,
            locale: $locale,
            profile: self::stringValue($vars, 'profile', self::resolveProfile()),
            scopeType: $scopeType,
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

    /** @return array{installation_id: string, scope_type: string, scope_id: string} */
    public function scopeColumns(): array
    {
        return [
            'installation_id' => $this->installationId,
            'scope_type' => $this->scopeType,
            'scope_id' => $this->siteId,
        ];
    }

    public function equals(object $other): bool
    {
        $o = self::from($other);

        return $this->installationId === $o->installationId
            && $this->siteId === $o->siteId
            && $this->restoreEpoch === $o->restoreEpoch;
    }

    private static function resolveProfile(): string
    {
        if (function_exists('config')) {
            try {
                $configured = config('flexcms.profile');
                if (is_string($configured) && $configured !== '') {
                    return $configured;
                }
            } catch (\Throwable) {
                return 'cms';
            }
        }

        return 'cms';
    }

    /** @param array<mixed> $vars */
    private static function stringValue(array $vars, string $key, string $default): string
    {
        $value = $vars[$key] ?? null;

        return is_string($value) ? $value : $default;
    }
}
