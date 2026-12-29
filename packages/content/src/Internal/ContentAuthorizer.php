<?php

declare(strict_types=1);

namespace FlexCMS\Content\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Enums\PrincipalKind;
use CoreX\Access\GuestPrincipal;
use CoreX\Access\Principal as AccessPrincipal;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Exceptions\ContentException;
use Illuminate\Support\Facades\Auth;

/**
 * Single authorization gate for CMS Content operations (C2).
 * Enforces active ExecutionContext, non-guest Principal, and CoreX AccessChecker rights.
 */
final class ContentAuthorizer
{
    public function assertAllowed(
        ExecutionContext $scope,
        Principal $viewer,
        string $action,
        ?string $nodeId = null,
        ?string $fieldId = null,
    ): Principal {
        if (app()->bound(ExecutionContext::class)) {
            $boundScope = app(ExecutionContext::class);
            if (! $boundScope->equals($scope)) {
                throw new ContentException('hidden', 404, 'ExecutionContext binding mismatch.');
            }
        }

        if ($viewer instanceof GuestPrincipal
            || ($viewer instanceof AccessPrincipal && $viewer->kind === PrincipalKind::Guest)) {
            throw new ContentException('forbidden', 403, 'Guest cannot perform editorial content actions.');
        }

        $authUser = Auth::guard()->user();
        $principal = $authUser instanceof Principal ? $authUser : $viewer;

        if (app()->bound(AccessChecker::class)) {
            $checker = app(AccessChecker::class);
            $coreAction = match ($action) {
                'preview' => 'preview',
                'read' => 'read',
                'write', 'seal', 'section_write' => 'write',
                'publish' => 'publish',
                'panel' => 'panel',
                default => $action,
            };
            if (! $checker->allowed($principal, 'cms.document', $coreAction)) {
                $target = $nodeId !== null
                    ? ($fieldId !== null ? " on '{$nodeId}.{$fieldId}'" : " on '{$nodeId}'")
                    : '';
                throw new ContentException('forbidden', 403, "Action '{$action}'{$target} is denied for principal.");
            }
        }

        return $principal;
    }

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
