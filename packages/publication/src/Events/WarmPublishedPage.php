<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\WarmResult;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Queries\ResolvePage;

/**
 * Fills the page cache of a new release. An older release, an event from before a restore and a different
 * manifest are skipped. Only the keys of this release and epoch are written, so a later commit cannot redirect the work.
 */
final readonly class WarmPublishedPage
{
    public const string CONSUMER_NAME = 'flexcms/publication:warm_published_page';

    public function __construct(
        private ReleaseRepository $releases,
        private ResolvePage $pages,
        private PublicationAuthorizer $authorizer,
    ) {}

    public function handle(ExecutionContext $scope, PublicationReleased $event): WarmResult
    {
        $this->authorizer->assertWorkerContext($scope, null);
        if ($event->restoreEpoch !== $scope->restoreEpoch) {
            return new WarmResult('skipped_stale_epoch', $event->releaseNo, 0, []);
        }

        // The worker never moves the head.
        $head = $this->releases->head($scope);
        if ($head->releaseNo === null || $event->releaseNo < $head->releaseNo) {
            return new WarmResult('skipped_stale_release', $event->releaseNo, 0, []);
        }
        if ($event->releaseNo > $head->releaseNo) {
            return new WarmResult('skipped_uncommitted_release', $event->releaseNo, 0, []);
        }

        $manifest = $this->releases->load($scope, new ReleaseRef($scope->installationId, $scope->scope->scopeId, $event->releaseNo));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $event->manifestHash)) {
            return new WarmResult('skipped_hash_mismatch', $event->releaseNo, 0, []);
        }

        $warmedKeys = $this->pages->warm($scope, $manifest);

        return new WarmResult(
            status: 'warmed',
            generation: $event->releaseNo,
            warmedPages: count($warmedKeys),
            cacheKeys: $warmedKeys,
        );
    }
}
