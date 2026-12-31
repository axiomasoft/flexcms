<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use DomainException;
use FlexCMS\Foundation\Context\ExecutionContext;
use InvalidArgumentException;

final readonly class SiteChatContext
{
    public function __construct(
        public string $installationId,
        public string $accountId,
        public string $siteId,
        public string $locale,
    ) {
        self::assertSegment($installationId, 'installationId', 64);
        self::assertSegment($accountId, 'accountId', 128);
        self::assertSegment($siteId, 'siteId', 64);
        self::assertSegment($locale, 'locale', 32);
    }

    public static function fromExecutionContext(ExecutionContext $context): self
    {
        return new self(
            installationId: $context->installationId,
            accountId: $context->tenantId,
            siteId: $context->scope->scopeId,
            locale: $context->locale,
        );
    }

    public function equals(self $other): bool
    {
        return $this->installationId === $other->installationId
            && $this->accountId === $other->accountId
            && $this->siteId === $other->siteId
            && $this->locale === $other->locale;
    }

    public function assertSameSite(self $other): void
    {
        if ($this->installationId !== $other->installationId) {
            throw new DomainException('cross_installation_chat_context');
        }

        if ($this->accountId !== $other->accountId) {
            throw new DomainException('cross_account_chat_context');
        }

        if ($this->siteId !== $other->siteId) {
            throw new DomainException('cross_site_chat_context');
        }
    }

    public function spaceKey(): string
    {
        $canonical = sprintf(
            '%d:%s|%d:%s|%d:%s|%d:%s',
            strlen($this->installationId),
            $this->installationId,
            strlen($this->accountId),
            $this->accountId,
            strlen($this->siteId),
            $this->siteId,
            strlen($this->locale),
            $this->locale,
        );

        return 'cht-'.substr(hash('sha256', $canonical), 0, 32);
    }

    public function toSpaceId(): SpaceId
    {
        return SpaceId::from($this->spaceKey());
    }

    public function toTenantKey(): TenantKey
    {
        return TenantKey::from($this->spaceKey());
    }

    private static function assertSegment(string $value, string $field, int $maxLength): void
    {
        if ($value === '' || trim($value) !== $value || strlen($value) > $maxLength) {
            throw new InvalidArgumentException("invalid_chat_context:{$field}");
        }
    }
}
