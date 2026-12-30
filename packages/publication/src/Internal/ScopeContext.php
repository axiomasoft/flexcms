<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Site\Data\SiteRef;
use Tenant\Enums\IsolationMode;

/**
 * Pure scope normalizer bridging CoreX ExecutionContext, FlexCMS SiteRef,
 * and legacy host scope objects without importing any legacy site namespace.
 */
final readonly class ScopeContext
{
    public function __construct(
        public string $installationId,
        public string $tenantId,
        public string $siteId,
        public string $locale,
        public string $channel,
        public string $restoreEpoch,
        public string $deploymentId = 'default',
        public string $bindingId = 'default',
        public int $bindingGeneration = 1,
        public string $accountIncarnation = 'default',
        public int $version = 1,
        public ?string $workspaceId = null,
        public string $appId = '',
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
                channel: $scope->channel,
                restoreEpoch: $scope->restoreEpoch,
                appId: $scope->appId,
            );
        }

        if ($scope instanceof SiteRef) {
            return new self(
                installationId: $scope->installationId,
                tenantId: $scope->siteId,
                siteId: $scope->siteId,
                locale: 'ru',
                channel: 'web',
                restoreEpoch: str_repeat('0', 64),
            );
        }

        $installationId = self::stringProp($scope, 'installationId', '');
        $siteId = self::stringProp($scope, 'siteId', '');
        $tenantId = self::stringProp($scope, 'accountId', $siteId);
        if ($tenantId === '') {
            $tenantId = self::stringProp($scope, 'tenantId', $siteId);
        }
        $locale = self::stringProp($scope, 'locale', 'ru');
        if ($locale === '') {
            $locale = 'ru';
        }
        $rawChannel = property_exists($scope, 'channel') ? $scope->channel : null;
        $channel = 'web';
        if (is_string($rawChannel) && $rawChannel !== '') {
            $channel = $rawChannel;
        } elseif (is_array($rawChannel) && is_string($rawChannel['channel'] ?? null) && $rawChannel['channel'] !== '') {
            $channel = $rawChannel['channel'];
        }

        $workspaceId = null;
        if (property_exists($scope, 'workspaceId') && is_string($scope->workspaceId) && $scope->workspaceId !== '') {
            $workspaceId = $scope->workspaceId;
        }

        $version = property_exists($scope, 'version') && is_int($scope->version) ? $scope->version : 1;

        $deploymentId = 'default';
        $bindingId = 'default';
        $bindingGeneration = 1;
        $accountIncarnation = 'default';
        $restoreEpoch = str_repeat('0', 64);

        if (property_exists($scope, 'physical') && is_object($scope->physical)) {
            $phys = $scope->physical;
            $deploymentId = self::stringProp($phys, 'deploymentId', 'default');
            $bindingId = self::stringProp($phys, 'bindingId', 'default');
            $bindingGeneration = property_exists($phys, 'bindingGeneration') && is_int($phys->bindingGeneration)
                ? $phys->bindingGeneration
                : 1;
            $accountIncarnation = self::stringProp($phys, 'accountIncarnation', 'default');
            $epochCandidate = self::stringProp($phys, 'restoreEpoch', '');
            if (preg_match('/\A[0-9a-f]{64}\z/D', $epochCandidate) === 1) {
                $restoreEpoch = $epochCandidate;
            }
        }

        return new self(
            installationId: $installationId,
            tenantId: $tenantId,
            siteId: $siteId,
            locale: $locale,
            channel: $channel,
            restoreEpoch: $restoreEpoch,
            deploymentId: $deploymentId,
            bindingId: $bindingId,
            bindingGeneration: $bindingGeneration,
            accountIncarnation: $accountIncarnation,
            version: $version,
            workspaceId: $workspaceId,
        );
    }

    public function toExecutionContext(): ExecutionContext
    {
        $tenant = $this->tenantId !== '' ? $this->tenantId : '00000000-0000-7000-8000-000000000000';
        $site = $this->siteId !== '' ? $this->siteId : $tenant;
        $install = $this->installationId !== '' ? $this->installationId : $site;
        $epoch = preg_match('/\A[0-9a-f]{64}\z/D', $this->restoreEpoch) === 1
            ? $this->restoreEpoch
            : str_repeat('0', 64);

        $appId = $this->appId !== '' ? $this->appId : ExecutionContext::defaultAppIdForInstallation($install);

        return new ExecutionContext(
            installationId: $install,
            tenantId: $tenant,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenant, 'site', $site),
            locale: $this->locale !== '' ? $this->locale : 'ru',
            channel: $this->channel !== '' ? $this->channel : 'web',
            restoreEpoch: $epoch,
            appId: $appId,
        );
    }

    public function equals(object $other): bool
    {
        $o = self::from($other);

        return $this->installationId === $o->installationId
            && $this->siteId === $o->siteId
            && $this->tenantId === $o->tenantId
            && $this->restoreEpoch === $o->restoreEpoch;
    }

    public function physicalKey(): string
    {
        return sprintf(
            '%s:%s:%d:%s',
            $this->deploymentId,
            $this->bindingId,
            $this->bindingGeneration,
            $this->accountIncarnation,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'installationId' => $this->installationId,
            'tenantId' => $this->tenantId,
            'siteId' => $this->siteId,
            'locale' => $this->locale,
            'channel' => $this->channel,
            'restoreEpoch' => $this->restoreEpoch,
            'deploymentId' => $this->deploymentId,
            'bindingId' => $this->bindingId,
            'bindingGeneration' => $this->bindingGeneration,
            'accountIncarnation' => $this->accountIncarnation,
            'version' => $this->version,
            'workspaceId' => $this->workspaceId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $epoch = is_string($data['restoreEpoch'] ?? null) ? $data['restoreEpoch'] : str_repeat('0', 64);
        if (preg_match('/\A[0-9a-f]{64}\z/D', $epoch) !== 1) {
            $epoch = str_repeat('0', 64);
        }

        return new self(
            installationId: is_string($data['installationId'] ?? null) ? $data['installationId'] : '',
            tenantId: is_string($data['tenantId'] ?? null) ? $data['tenantId'] : (is_string($data['accountId'] ?? null) ? $data['accountId'] : ''),
            siteId: is_string($data['siteId'] ?? null) ? $data['siteId'] : '',
            locale: is_string($data['locale'] ?? null) ? $data['locale'] : 'ru',
            channel: is_string($data['channel'] ?? null) ? $data['channel'] : 'web',
            restoreEpoch: $epoch,
            deploymentId: is_string($data['deploymentId'] ?? null) ? $data['deploymentId'] : 'default',
            bindingId: is_string($data['bindingId'] ?? null) ? $data['bindingId'] : 'default',
            bindingGeneration: is_int($data['bindingGeneration'] ?? null) ? $data['bindingGeneration'] : 1,
            accountIncarnation: is_string($data['accountIncarnation'] ?? null) ? $data['accountIncarnation'] : 'default',
            version: is_int($data['version'] ?? null) ? $data['version'] : 1,
            workspaceId: is_string($data['workspaceId'] ?? null) ? $data['workspaceId'] : null,
        );
    }

    private static function stringProp(object $object, string $property, string $default): string
    {
        $vars = get_object_vars($object);
        $val = $vars[$property] ?? null;

        return is_string($val) ? $val : $default;
    }
}
