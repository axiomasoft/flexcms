<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\AccessDecider;
use Flex\Content\Documents\Revision;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Exceptions\PublicationException;
use Illuminate\Contracts\Auth\Guard;

/**
 * Authorization gate for CMS Publication operations backed by CoreX AccessChecker.
 * Denies by default when a principal lacks the required right or is unauthenticated.
 */
final class PublicationAuthorizer
{
    public function __construct(
        private readonly ?AccessChecker $accessChecker = null,
    ) {}

    public function assertAllowed(
        ExecutionContext $scope,
        ?Principal $viewer,
        string $right = 'publish',
    ): Principal {
        $principal = $this->resolvePrincipal($viewer);
        if (! $principal instanceof Principal) {
            throw new PublicationException('forbidden', 403, 'Authenticated principal is required for publication actions.');
        }

        $checker = $this->checker();
        if ($checker instanceof AccessChecker && ! $checker->allowed($principal, 'cms.publication', $right)) {
            // Fall back to legacy resource key 'sit.node' if AccessChecker denies 'cms.publication'
            if (! $checker->allowed($principal, 'sit.node', $right)) {
                throw new PublicationException('forbidden', 403, "Right '{$right}' is denied for principal.");
            }
        }

        return $principal;
    }

    /**
     * @param  list<Revision>  $affectedRevisions
     */
    public function assertDocumentsAllowed(
        ExecutionContext $scope,
        ?Principal $viewer,
        array $affectedRevisions,
        string $right = 'publish',
    ): Principal {
        $principal = $this->assertAllowed($scope, $viewer, $right);
        $checker = $this->checker();
        if ($checker instanceof AccessChecker) {
            foreach ($affectedRevisions as $rev) {
                $allowed = $checker instanceof AccessDecider
                    ? $checker->decide($principal, 'cms.document', $right, $rev)->isAllowed()
                    : $checker->canOnRecord($principal, $right, $rev);
                if (! $allowed) {
                    throw new PublicationException(
                        'forbidden',
                        403,
                        "Access denied for document '{$rev->key->document->nodeId}' ({$rev->key->document->locale}).",
                    );
                }
            }
        }

        return $principal;
    }

    public function assertPublicReadContext(ExecutionContext $scope, ?Principal $viewer): void
    {
        if ($scope->installationId === '' || $scope->scope->scopeId === '') {
            throw new PublicationException('hidden', 404, 'Site context is missing.');
        }
    }

    public function assertWorkerContext(ExecutionContext $scope, ?Principal $viewer): void
    {
        if ($scope->installationId === '' || $scope->scope->scopeId === '') {
            throw new PublicationException('hidden', 404, 'Worker site context is missing.');
        }
    }

    /**
     * @return array{principal: Principal, permissionVersion: string}
     */
    public function lockAndVerify(ExecutionContext $scope, ?Principal $viewer, string $right = 'publish'): array
    {
        $principal = $this->assertAllowed($scope, $viewer, $right);
        $permVersion = CanonicalJson::hash([
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'principalId' => $principal->principalId(),
            'right' => $right,
            'restoreEpoch' => $scope->restoreEpoch,
        ]);

        return [
            'principal' => $principal,
            'permissionVersion' => $permVersion,
        ];
    }

    public function snapshotPermissionVersion(ExecutionContext $scope, ?Principal $viewer, string $right = 'publish'): string
    {
        return $this->lockAndVerify($scope, $viewer, $right)['permissionVersion'];
    }

    private function resolvePrincipal(?Principal $viewer): ?Principal
    {
        if ($viewer instanceof Principal) {
            return $viewer;
        }
        if (function_exists('app') && app()->bound(Guard::class)) {
            $user = app(Guard::class)->user();
            if ($user instanceof Principal) {
                return $user;
            }
        }

        return null;
    }

    private function checker(): ?AccessChecker
    {
        if ($this->accessChecker instanceof AccessChecker) {
            return $this->accessChecker;
        }
        if (function_exists('app') && app()->bound(AccessChecker::class)) {
            return app(AccessChecker::class);
        }

        return null;
    }
}
