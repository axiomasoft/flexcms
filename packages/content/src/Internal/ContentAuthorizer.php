<?php

declare(strict_types=1);

namespace Flex\Content\Internal;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\GuestPrincipal;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

/**
 * Single authorization gate for CMS Content operations (C2).
 * Enforces active ExecutionContext, non-guest Principal, and Flex AccessChecker rights.
 */
final readonly class ContentAuthorizer
{
    public function __construct(
        private AccessChecker $accessChecker,
        private ?ContextStateHolder $contexts = null,
        private ?AuthFactory $auth = null,
    ) {}

    /**
     * Checks site-level `cms.document` permission for `$action`.
     * `$nodeId` and `$fieldId` are diagnostic labels used only in the 403 error message,
     * not per-document or per-field ACL checks.
     */
    public function assertAllowed(
        ExecutionContext $scope,
        Principal $viewer,
        string $action,
        ?string $nodeId = null,
        ?string $fieldId = null,
    ): Principal {
        $boundScope = $this->contexts?->current();
        if ($boundScope instanceof ExecutionContext && ! $boundScope->equals($scope)) {
            throw new ContentException('hidden', 404, 'ExecutionContext binding mismatch.');
        }

        if ($viewer instanceof GuestPrincipal
            || ($viewer instanceof AccessPrincipal && $viewer->kind === PrincipalKind::Guest)) {
            throw new ContentException('forbidden', 403, 'Guest cannot perform editorial content actions.');
        }

        $authUser = $this->auth?->guard()->user();
        $principal = $authUser instanceof Principal ? $authUser : $viewer;

        $coreAction = match ($action) {
            'preview' => 'preview',
            'read' => 'read',
            'write', 'seal', 'section_write' => 'write',
            'publish' => 'publish',
            'panel' => 'panel',
            default => $action,
        };
        if (! $this->accessChecker->allowed($principal, 'cms.document', $coreAction)) {
            $target = $nodeId !== null
                ? ($fieldId !== null ? " on '{$nodeId}.{$fieldId}'" : " on '{$nodeId}'")
                : '';
            throw new ContentException('forbidden', 403, "Action '{$action}'{$target} is denied for principal.");
        }

        return $principal;
    }

    /**
     * Non-throwing variant of `assertAllowed()`.
     * `$nodeId` and `$fieldId` are diagnostic labels only; access is checked on `cms.document`.
     */
    public function can(
        ExecutionContext $scope,
        Principal $viewer,
        string $action,
        ?string $nodeId = null,
        ?string $fieldId = null,
    ): bool {
        try {
            $this->assertAllowed($scope, $viewer, $action, $nodeId, $fieldId);

            return true;
        } catch (ContentException) {
            return false;
        }
    }
}
