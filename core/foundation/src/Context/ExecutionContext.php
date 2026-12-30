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
    ) {
        if ($installationId === '' || $tenantId === '' || $locale === '' || $channel === '') {
            throw new InvalidArgumentException('ExecutionContext identifiers, locale, and channel must be non-empty.');
        }
        if ($scope->tenantId !== $tenantId) {
            throw new InvalidArgumentException('ExecutionContext scope.tenantId must match tenantId.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) !== 1) {
            throw new InvalidArgumentException('ExecutionContext restoreEpoch must be a 64-character lowercase hex string.');
        }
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
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromScalarProjection(array $data): self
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

        return new self(
            installationId: $installationId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::from($isolationMode),
            scope: new ScopeDimension($tenantId, $scopeType, $scopeId),
            locale: $locale,
            channel: $channel,
            restoreEpoch: $restoreEpoch,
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
            && $this->restoreEpoch === $other->restoreEpoch;
    }
}
