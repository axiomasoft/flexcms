<?php

declare(strict_types=1);

namespace App\Publication;

use Closure;
use FlexCMS\Content\Blueprints\Snapshots\CollectionKey;
use FlexCMS\Content\Blueprints\Snapshots\ExpectedSourceDigest;
use FlexCMS\Content\Blueprints\Snapshots\RecordSnapshot;
use FlexCMS\Content\Blueprints\Snapshots\SnapshotCheck;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Support\SnapshotNormalizer;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host adapter connecting CMS Publication to Blueprint collection snapshots
 * without coupling Publication or app/ to dev-only demo packages.
 */
final readonly class StudioPoints implements SnapshotVerifier
{
    /**
     * @param  ?Closure(SiteScope, Viewer, CollectionKey, string): RecordSnapshot  $prepareCallback
     * @param  ?Closure(SiteScope, Viewer, ExpectedSourceDigest): SnapshotCheck  $confirmCallback
     */
    public function __construct(
        private ?Closure $prepareCallback = null,
        private ?Closure $confirmCallback = null,
    ) {}

    public function prepare(SiteScope $scope, Viewer $viewer, CollectionKey $key, string $revision = 'draft'): RecordSnapshot
    {
        if (! $this->prepareCallback instanceof Closure) {
            throw new PublicationException('snapshot_provider_unconfigured', 503, 'Snapshot prepare callback is not configured.');
        }

        return ($this->prepareCallback)($scope, $viewer, $key, $revision);
    }

    public function confirm(object $scope, object $viewer, string $collectionName, array $snapshotData): array
    {
        if (! $scope instanceof SiteScope || ! $viewer instanceof Viewer) {
            return ['status' => 'denied', 'reason' => 'invalid_scope', 'actualDigest' => ''];
        }
        try {
            $verified = SnapshotNormalizer::verifyAndNormalize($scope, $snapshotData, $collectionName);
        } catch (PublicationException $e) {
            return [
                'status' => $e->httpStatus === 403 ? 'denied' : 'source_changed',
                'reason' => $e->errorCode,
                'actualDigest' => is_string($e->details['actualDigest'] ?? null) ? $e->details['actualDigest'] : '',
            ];
        }

        if (! $this->confirmCallback instanceof Closure) {
            return [
                'status' => 'unchanged',
                'actualDigest' => $verified['sourceDigest'],
            ];
        }

        $key = new CollectionKey(collection: $collectionName, filters: ['collectionKey' => (string) $verified['collectionKey']]);
        $check = ($this->confirmCallback)($scope, $viewer, new ExpectedSourceDigest($key, $verified['sourceDigest']));

        $result = ['status' => $check->status];
        if ($check->reason !== null) {
            $result['reason'] = $check->reason;
        }
        if ($check->actualDigest !== null) {
            $result['actualDigest'] = $check->actualDigest;
        }

        return $result;
    }
}
