<?php

declare(strict_types=1);

namespace Flex\Access\Enums;

use AzGuard\Kernel\Identity\SubjectRef;
use Flex\Foundation\Context\Enums\PrincipalType;
use Packman\Attributes\Api;

/**
 * Maps an authenticated principal to its allowed channels and grant subject.
 */
#[Api(since: '2.0')]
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

    /** Subject type that AzGuard grants are stored under; staff grants belong to the `staff_user` model. */
    public function subjectType(): string
    {
        return $this === self::Staff ? 'staff_user' : $this->value;
    }

    public function subject(string $id): SubjectRef
    {
        return SubjectRef::of($this->subjectType(), $id);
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
