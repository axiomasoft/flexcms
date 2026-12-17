<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\CurrentWorkScope;
use FlexCMS\Sites\{ActionRequest, Authorize, Denied, Node, NodeOperation, ResolveSite, SiteScope, SitesModule, Viewer};
use FlexCMS\Sites\Contracts\PageConsumers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

final readonly class StoredPageConsumers implements PageConsumers
{
    public function register(SiteScope $scope, Viewer $viewer, string $nodeId, string $title): string
    {
        app(Authorize::class)->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        if (!app(AccessChecker::class)->allowed(auth()->user(), SitesModule::NODE, 'write')) {
            throw new Denied;
        }
        if (!preg_match('/^page-[a-f0-9]{64}$/D', $nodeId)) { throw new Denied('consumer_identity', 422); }
        NodeOperation::validateTitle($title);
        if (DB::connection()->transactionLevel() < 1 || !app()->bound('sites.data')) {
            throw new \LogicException('sites.consumer_requires_write_transaction');
        }
        app(CurrentWorkScope::class)->assert(app('sites.data'), DB::connection());
        $id = $this->identity($scope, $nodeId);
        // A savepoint also protects callers that catch a denied per-record decision.
        return DB::transaction(function () use ($scope, $viewer, $nodeId, $title, $id): string {
            $key = $scope->key()->columns();
            $subject = ['principal_type' => 'user', 'principal_id' => app('sites.data')->principalId];
            DB::table('sit_sites')->where($key)->sharedLock()->first();
            DB::table('sit_users')->where($key)->where('subject_id', $subject['principal_id'])->sharedLock()->first();
            $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
            DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', SitesModule::NODE)
                ->sharedLock()->get(['action', 'scope']);
            DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);
            app(Authorize::class)->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
            // The scoped unique slug stores the immutable Content ID, never the editable URL.
            // UUIDv5 makes registration/replay stable without a second mapping/schema owner.
            DB::table('sit_nodes')->insertOrIgnore($key + [
                'id' => $id, 'slug' => $nodeId, 'title' => $title, 'version' => 1,
            ]);
            $node = Node::query()->where($key)->where('id', $id)->lockForUpdate()->first();
            if ($node === null || $node->slug !== $nodeId) { throw new Denied('consumer_identity_conflict', 409); }
            app(Authorize::class)->handle($scope, $viewer, new ActionRequest('pages', 'edit', ['title'], $id))->enforce();
            return $id;
        });
    }

    public function resolve(SiteScope $scope, string $nodeId, ?string $legacySlug = null): ?Node
    {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope) { throw new Denied('hidden', 404); }
        app(ResolveSite::class)->assertCurrent($scope);
        $nodes = Node::query()->where($scope->key()->columns());
        if (preg_match('/^page-[a-f0-9]{64}$/D', $nodeId)) {
            return (clone $nodes)->where('id', $this->identity($scope, $nodeId))->where('slug', $nodeId)->first();
        }
        // Explicit W1 compatibility: UUID, then the historic slug-based identities.
        if (Str::isUuid($nodeId) && ($node = (clone $nodes)->where('id', $nodeId)->first()) !== null) { return $node; }
        if ($legacySlug !== null && $legacySlug !== '' && ($node = (clone $nodes)->where('slug', $legacySlug)->first()) !== null) { return $node; }
        return (clone $nodes)->where('slug', $nodeId)->first();
    }

    private function identity(SiteScope $scope, string $nodeId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode([
            'flexcms.sites.page-consumer.v1', $scope->installationId, $scope->siteId, $nodeId,
        ], JSON_THROW_ON_ERROR))->toString();
    }
}
