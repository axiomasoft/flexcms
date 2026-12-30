<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context;

use InvalidArgumentException;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;

final readonly class ExecutionContext
{
    public function __construct(
        public string $installationId,
        public string $tenantId,
        public IsolationMode $isolationMode,
        public ScopeDimension $scope,
        public string $locale,
        public string $channel,
        public string $restoreEpoch,
        public string $appId,
    ) {
        if ($installationId === '' || $tenantId === '' || $locale === '' || $channel === '' || $appId === '') {
            throw new InvalidArgumentException('ExecutionContext identifiers, appId, locale, and channel must be non-empty.');
        }
        if ($scope->tenantId !== $tenantId) {
            throw new InvalidArgumentException('ExecutionContext scope.tenantId must match tenantId.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) !== 1) {
            throw new InvalidArgumentException('ExecutionContext restoreEpoch must be a 64-character lowercase hex string.');
        }
    }

    /**
     * Computes deterministic RFC 4122 UUIDv5 for the default App of an installation.
     */
    public static function defaultAppIdForInstallation(string $installationId, string $name = 'default'): string
    {
        $hex = str_replace('-', '', strtolower($installationId));
        $namespaceBytes = preg_match('/\A[0-9a-f]{32}\z/D', $hex) === 1
            ? (string) hex2bin($hex)
            : substr(hash('sha256', $installationId, true), 0, 16);

        $digest = sha1($namespaceBytes.$name, true);
        $bytes = substr($digest, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50); // version 5
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // RFC 4122 variant

        $uuidHex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($uuidHex, 0, 8),
            substr($uuidHex, 8, 4),
            substr($uuidHex, 12, 4),
            substr($uuidHex, 16, 4),
            substr($uuidHex, 20, 12),
        );
    }

    public function toSelection(?ProfileRef $profile = null): Selection
    {
        return match ($this->isolationMode) {
            IsolationMode::Single => Selection::single(new IsolationIdentity('tenant', $this->tenantId)),
            IsolationMode::Tenant => Selection::tenant(
                new IsolationIdentity('tenant', $this->tenantId),
                $profile ?? new ProfileRef('saas', 1),
            ),
            IsolationMode::Central => Selection::central($profile ?? new ProfileRef('control', 1)),
        };
    }

    /**
     * @return array{
     *     installationId: string,
     *     tenantId: string,
     *     isolationMode: string,
     *     scopeType: string,
     *     scopeId: string,
     *     locale: string,
     *     channel: string,
     *     restoreEpoch: string,
     *     appId: string,
     * }
     */
    public function toScalarProjection(): array
    {
        return [
            'installationId' => $this->installationId,
            'tenantId' => $this->tenantId,
            'isolationMode' => $this->isolationMode->value,
            'scopeType' => $this->scope->scopeType,
            'scopeId' => $this->scope->scopeId,
            'locale' => $this->locale,
            'channel' => $this->channel,
            'restoreEpoch' => $this->restoreEpoch,
            'appId' => $this->appId,
        ];
    }

    /**
     * Hydrates ExecutionContext from a scalar projection.
     * Supports a 1-release-window fallback to the installation's default app when `appId` is absent.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromScalarProjection(array $data, ?string $defaultAppId = null): self
    {
        $installationId = $data['installationId'] ?? null;
        $tenantId = $data['tenantId'] ?? null;
        $isolationMode = $data['isolationMode'] ?? null;
        $scopeType = $data['scopeType'] ?? null;
        $scopeId = $data['scopeId'] ?? null;
        $locale = $data['locale'] ?? null;
        $channel = $data['channel'] ?? null;
        $restoreEpoch = $data['restoreEpoch'] ?? null;

        if (! is_string($installationId)
            || ! is_string($tenantId)
            || ! is_string($isolationMode)
            || ! is_string($scopeType)
            || ! is_string($scopeId)
            || ! is_string($locale)
            || ! is_string($channel)
            || ! is_string($restoreEpoch)) {
            throw new InvalidArgumentException('Invalid ExecutionContext scalar projection.');
        }

        if (array_key_exists('appId', $data)) {
            $appId = $data['appId'];
            if (! is_string($appId) || $appId === '') {
                throw new InvalidArgumentException('Invalid ExecutionContext appId in scalar projection.');
            }
        } else {
            $appId = $defaultAppId !== null && $defaultAppId !== ''
                ? $defaultAppId
                : self::defaultAppIdForInstallation($installationId);
        }

        return new self(
            installationId: $installationId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::from($isolationMode),
            scope: new ScopeDimension($tenantId, $scopeType, $scopeId),
            locale: $locale,
            channel: $channel,
            restoreEpoch: $restoreEpoch,
            appId: $appId,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'installationId' => $this->installationId,
            'tenantId' => $this->tenantId,
            'isolationMode' => $this->isolationMode->value,
            'scope' => $this->scope->toArray(),
            'locale' => $this->locale,
            'channel' => $this->channel,
            'restoreEpoch' => $this->restoreEpoch,
            'appId' => $this->appId,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->installationId === $other->installationId
            && $this->tenantId === $other->tenantId
            && $this->isolationMode === $other->isolationMode
            && $this->scope->equals($other->scope)
            && $this->locale === $other->locale
            && $this->channel === $other->channel
            && $this->restoreEpoch === $other->restoreEpoch
            && $this->appId === $other->appId;
    }
}
