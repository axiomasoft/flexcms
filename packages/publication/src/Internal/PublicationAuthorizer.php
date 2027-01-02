<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Data\AccessDecision;
use Flex\Content\Documents\Revision;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Exceptions\PublicationException;

/**
 * Authorization gate for CMS Publication operations backed by Flex AccessChecker.
 * Denies by default when a principal lacks the required right.
 */
final readonly class PublicationAuthorizer
{
    public function __construct(
        private AccessChecker $accessChecker,
        private ?ContextStateHolder $contexts = null,
    ) {}

    public function accessChecker(): AccessChecker
    {
        return $this->accessChecker;
    }

    public function assertAllowed(
        ExecutionContext $scope,
        Principal $viewer,
        string $right = 'publish',
    ): Principal {
        $this->assertScopeBound($scope);
        if (! $this->accessChecker->allowed($viewer, 'cms.publication', $right)) {
            throw new PublicationException('forbidden', 403, "Right '{$right}' is denied for principal.");
        }

        return $viewer;
    }

    /**
     * @param  list<Revision>  $affectedRevisions
     */
    public function assertDocumentsAllowed(
        ExecutionContext $scope,
        Principal $viewer,
        array $affectedRevisions,
        string $right = 'publish',
        bool $checkPublicationRight = true,
    ): Principal {
        if ($checkPublicationRight) {
            $principal = $this->assertAllowed($scope, $viewer, $right);
        } else {
            $this->assertScopeBound($scope);
            $principal = $viewer;
        }
        $allowed = $this->accessChecker instanceof AccessDecider
            ? array_map(static fn (AccessDecision $decision): bool => $decision->isAllowed(), $this->accessChecker->decideMany($principal, 'cms.document', $right, $affectedRevisions))
            : array_map(fn (Revision $revision): bool => $this->accessChecker->canOnRecord($principal, $right, $revision), $affectedRevisions);
        foreach ($affectedRevisions as $index => $revision) {
            if ($allowed[$index] !== true) {
                throw new PublicationException(
                    'forbidden',
                    403,
                    "Access denied for document '{$revision->key->document->nodeId}' ({$revision->key->document->locale}).",
                );
            }
        }

        return $principal;
    }

    private function assertScopeBound(ExecutionContext $scope): void
    {
        $bound = $this->contexts?->current();
        if ($bound instanceof ExecutionContext && ! $bound->equals($scope)) {
            throw new PublicationException('hidden', 404, 'ExecutionContext binding mismatch.');
        }
    }

    public function assertMediaAllowed(Principal $viewer): void
    {
        if (! $this->accessChecker->allowed($viewer, 'media.asset', 'read')) {
            throw new PublicationException('forbidden', 403, 'Media read permission required.');
        }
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
    public function lockAndVerify(ExecutionContext $scope, Principal $viewer, string $right = 'publish'): array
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

    public function snapshotPermissionVersion(ExecutionContext $scope, Principal $viewer, string $right = 'publish'): string
    {
        return $this->lockAndVerify($scope, $viewer, $right)['permissionVersion'];
    }
}
