<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Context\Contracts\{CurrentWorkScope, DataScopeFactory, TenantContextResolver, WorkScopeRunner};
use Illuminate\Support\Facades\DB;

final readonly class NodeOperation
{
    public function __construct(private Authorize $authorize) {}

    public function published(SiteScope $scope, Viewer $viewer, string $slug): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('pages', 'read_public', ['slug', 'title']))->enforce();
        $node = DB::table('sit_nodes')->where($scope->key()->columns())->where('slug', $slug)
            ->whereNotNull('published_title')->first(['slug', 'published_title as title']);
        return $node ? (array) $node : throw new Denied('hidden', 404);
    }

    public function index(SiteScope $scope, Viewer $viewer): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        $visible = app(Queries\VisibleRecords::class)->apply($scope, auth()->user(), Node::query(), 'preview');
        $items = [];
        foreach ($visible->orderBy('id')->pluck('id') as $id) {
            $request = new ActionRequest('pages', 'preview', ['title'], $id);
            if ($this->authorize->handle($scope, $viewer, $request)->allowed) {
                $items[] = $id;
            }
        }
        return $items;
    }

    public function preview(SiteScope $scope, Viewer $viewer, string $id): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('pages', 'preview', ['title'], $id))->enforce();
        $node = DB::table('sit_nodes')->where($scope->key()->columns())->where('id', $id)->first(['title', 'version']);
        return $node ? (array) $node : throw new Denied('hidden', 404);
    }

    public function edit(SiteScope $scope, Viewer $viewer, string $id, int $version, array $input): int
    {
        $request = new ActionRequest('pages', 'edit', array_keys($input), $id);
        if ($request->fields === ['title']) {
            self::validateTitle($input['title']);
        }
        $write = function () use ($scope, $viewer, $request, $id, $version, $input) {
            $this->authorize->handle($scope, $viewer, $request)->enforce();
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
            app(CurrentWorkScope::class)->assert($data, DB::connection());
            $key = $scope->key()->columns();
            DB::table('sit_sites')->where($key)->sharedLock()->first();
            DB::table('sit_users')->where($key)->where('subject_id', $data->principalId)->sharedLock()->first();
            // Keep the grant used by the final decision stable until the compare-and-set commits.
            $subject = ['principal_type' => 'user', 'principal_id' => $data->principalId];
            $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
            DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', SitesModule::NODE)
                ->sharedLock()->get(['action', 'scope']);
            DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);
            $node = DB::table('sit_nodes')->where($key)->where('id', $id);
            $current = (clone $node)->lockForUpdate()->value('version');
            $this->authorize->handle($scope, $viewer, $request)->enforce();
            if ($current !== $version || $node->where('version', $version)->update(['title' => $input['title'], 'version' => $version + 1]) !== 1) {
                throw new Denied('conflict', 409);
            }
            return $version + 1;
        };
        // Stored work already owns its admission. Staff writes need one until commit or rollback.
        return DB::transaction(fn () => app()->bound('sites.data')
            ? app(WorkScopeRunner::class)->run(app('sites.data'), $write)
            : $write());
    }

    public static function validateTitle(mixed $value): void
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 255 || strpbrk($value, "<>\0") !== false) {
            throw new Denied('title', 422);
        }
    }
}
