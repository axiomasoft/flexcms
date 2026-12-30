<?php

declare(strict_types=1);

namespace FlexCMS\Access\Enums;

use FlexCMS\Foundation\Context\Enums\PrincipalType;

/**
 * Six canonical principal kinds for FlexCMS v2 (contract K04).
 */
enum PrincipalKind: string
{
    case Staff = 'staff';
    case Customer = 'customer';
    case Guest = 'guest';
    case ApiKey = 'api_key';
    case Service = 'service';
    case AiAgent = 'ai_agent';

    public function toPrincipalType(): PrincipalType
    {
        return match ($this) {
            self::Staff, self::Customer, self::Guest, self::Service => PrincipalType::User,
            self::ApiKey => PrincipalType::ApiKey,
            self::AiAgent => PrincipalType::Agent,
        };
    }

    /** @return list<string> */
    public function allowedChannels(): array
    {
        return match ($this) {
            self::Staff => ['admin_ui', 'http_api', 'cli'],
            self::Customer, self::Guest => ['web', 'http_api'],
            self::ApiKey => ['http_api'],
            self::Service => ['cli', 'queue'],
            self::AiAgent => ['mcp'],
        };
    }

    public function canAccessAdmin(): bool
    {
        return $this === self::Staff;
    }

    public function isAuthenticated(): bool
    {
        return $this !== self::Guest;
    }
}
