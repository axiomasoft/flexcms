<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\CurrentWorkScope;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

final readonly class StoredPageConsumers implements PageConsumers
{
    public function register(SiteScope $scope, Viewer $viewer, string $nodeId): string
    {
        app(Authorize::class)->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser || ! app(AccessChecker::class)->allowed($user, SitesModule::NODE, 'write')) {
            throw new Denied;
        }
        if (preg_match('/^page-[a-f0-9]{64}$/D', $nodeId) !== 1) {
            throw new Denied('consumer_identity', 422);
        }
        $dataContext = app(SiteDataContext::class);
        if (DB::connection()->transactionLevel() < 1 || ! $dataContext->has()) {
            throw new \LogicException('sites.consumer_requires_write_transaction');
        }
        $data = $dataContext->current();
        app(CurrentWorkScope::class)->assert($data, DB::connection());
        $id = $this->identity($scope, $nodeId);

        // A savepoint also protects callers that catch a denied per-record decision.
        return DB::transaction(function () use ($scope, $viewer, $nodeId, $id, $data): string {
            $key = $scope->key()->columns();
            app(SiteAccessGuard::class)->lockForWrite($scope, $data->principalId);
            app(Authorize::class)->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
            // The scoped unique slug stores the immutable Content ID, never the editable URL.
            // UUIDv5 makes registration/replay stable without a second mapping/schema owner.
            DB::table('sit_nodes')->insertOrIgnore($key + [
                'id' => $id, 'slug' => $nodeId, 'title' => 'Content '.$nodeId, 'version' => 1,
            ]);
            $nodeQuery = Node::query()->where($key)->where('id', $id);
            $nodeQuery->getQuery()->lockForUpdate();
            $node = $nodeQuery->first();
            if ($node === null || $node->slug !== $nodeId) {
                throw new Denied('consumer_identity_conflict', 409);
            }
            app(Authorize::class)->registerPageConsumer($scope, $viewer, $id)->enforce();

            return $id;
        });
    }

    public function resolve(SiteScope $scope, string $nodeId, ?string $legacySlug = null): ?Node
    {
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope)) {
            throw new Denied('hidden', 404);
        }
        app(ResolveSite::class)->assertCurrent($scope);
        $nodes = Node::query()->where($scope->key()->columns());
        if (preg_match('/^page-[a-f0-9]{64}$/D', $nodeId) === 1) {
            return (clone $nodes)->where('id', $this->identity($scope, $nodeId))->where('slug', $nodeId)->first();
        }
        // Explicit W1 compatibility: UUID, then the historic slug-based identities.
        if (Str::isUuid($nodeId) && ($node = (clone $nodes)->where('id', $nodeId)->first()) !== null) {
            return $node;
        }
        if ($legacySlug !== null && $legacySlug !== '' && ($node = (clone $nodes)->where('slug', $legacySlug)->first()) !== null) {
            return $node;
        }

        return (clone $nodes)->where('slug', $nodeId)->first();
    }

    public function consumerVersion(SiteScope $scope, string $consumer, bool $lock = false): ?int
    {
        $query = DB::table('sit_nodes')->where($scope->key()->columns())->where('id', $consumer);
        if ($lock) {
            $query->sharedLock();
        }
        $version = $query->value('version');

        return $version === null ? null : (int) $version;
    }

    public function hasPublishedSlug(SiteScope $scope, string $slug): bool
    {
        return DB::table('sit_nodes')
            ->where($scope->key()->columns())
            ->where('slug', $slug)
            ->whereNotNull('published_title')
            ->exists();
    }

    private function identity(SiteScope $scope, string $nodeId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode([
            'flexcms.sites.page-consumer.v1', $scope->installationId, $scope->siteId, $nodeId,
        ], JSON_THROW_ON_ERROR))->toString();
    }
}
