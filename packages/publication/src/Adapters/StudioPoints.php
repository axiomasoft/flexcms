<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Closure;
use Flex\Content\Blueprints\Snapshots\CollectionKey;
use Flex\Content\Blueprints\Snapshots\ExpectedSourceDigest;
use Flex\Content\Blueprints\Snapshots\RecordSnapshot;
use Flex\Content\Blueprints\Snapshots\SnapshotCheck;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ScopeContext;
use Flex\Publication\Support\SnapshotNormalizer;

final readonly class StudioPoints implements SnapshotVerifier
{
    /**
     * @param  ?Closure(ExecutionContext, Principal, CollectionKey, string): RecordSnapshot  $prepareCallback
     * @param  ?Closure(ExecutionContext, Principal, ExpectedSourceDigest): SnapshotCheck  $confirmCallback
     */
    public function __construct(
        private ?Closure $prepareCallback = null,
        private ?Closure $confirmCallback = null,
    ) {}

    public function prepare(ExecutionContext $scope, Principal $viewer, CollectionKey $key, string $revision = 'draft'): RecordSnapshot
    {
        if (! $this->prepareCallback instanceof Closure) {
            throw new PublicationException('snapshot_provider_unconfigured', 503, 'Snapshot prepare callback is not configured.');
        }

        return ($this->prepareCallback)($scope, $viewer, $key, $revision);
    }

    public function confirm(object $scope, object $viewer, string $collectionName, array $snapshotData): array
    {
        if (! $viewer instanceof Principal) {
            return ['status' => 'denied', 'reason' => 'invalid_scope', 'actualDigest' => ''];
        }
        $ctx = ScopeContext::from($scope)->toExecutionContext();
        try {
            $verified = SnapshotNormalizer::verifyAndNormalize($ctx, $snapshotData, $collectionName);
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
        $check = ($this->confirmCallback)($ctx, $viewer, new ExpectedSourceDigest($key, $verified['sourceDigest']));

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
