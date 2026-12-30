<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Tools\Exceptions\AiActionForbiddenException;

/**
 * Hard server-side stop-list for PrincipalKind::AiAgent (K05).
 * Blocks dangerous categories unconditionally, even when the delegating user is an admin.
 */
final readonly class AiAgentPolicyGuard
{
    /** @var list<string> */
    public const array FORBIDDEN_CATEGORIES = [
        'publish',
        'delete',
        'force_delete',
        'manage_roles',
        'manage_secrets',
        'manage_billing',
        'install_extension',
    ];

    public function assertAllowed(
        PrincipalKind $principalKind,
        string $category,
        string $instance = '/mcp/v1/tools/call',
        string $correlationId = '',
    ): void {
        if ($principalKind !== PrincipalKind::AiAgent) {
            return;
        }

        $normalized = strtolower(trim($category));
        if (in_array($normalized, self::FORBIDDEN_CATEGORIES, true)) {
            throw new AiActionForbiddenException(
                category: $normalized,
                instance: $instance,
                correlationId: $correlationId,
            );
        }
    }

    public function isForbiddenForAiAgent(string $category): bool
    {
        return in_array(strtolower(trim($category)), self::FORBIDDEN_CATEGORIES, true);
    }
}
