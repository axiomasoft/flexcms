<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteDataContext;
use Illuminate\Support\Facades\DB;

final readonly class NodeOperation
{
    public function __construct(private Authorize $authorize) {}

    /** @return array<string, mixed> */
    public function published(SiteScope $scope, Viewer $viewer, string $slug): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('pages', 'read_public', ['slug', 'title']))->enforce();
        $node = DB::table('sit_nodes')->where($scope->key()->columns())->where('slug', $slug)
            ->whereNotNull('published_title')->first(['slug', 'published_title as title']);

        return $node !== null ? ['slug' => $node->slug, 'title' => $node->title] : throw new Denied('hidden', 404);
    }

    /** @return list<string> */
    public function index(SiteScope $scope, Viewer $viewer): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser) {
            throw new Denied;
        }
        $visible = app(Queries\VisibleRecords::class)->apply($scope, $user, Node::query(), 'preview');
        $visible->getQuery()->orderBy('id');
        $items = [];
        foreach ($visible->pluck('id') as $id) {
            if (! is_string($id)) {
                continue;
            }
            $request = new ActionRequest('pages', 'preview', ['title'], $id);
            if ($this->authorize->handle($scope, $viewer, $request)->allowed) {
                $items[] = $id;
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    public function preview(SiteScope $scope, Viewer $viewer, string $id): array
    {
        $this->authorize->handle($scope, $viewer, new ActionRequest('pages', 'preview', ['title'], $id))->enforce();
        $node = DB::table('sit_nodes')->where($scope->key()->columns())->where('id', $id)->first(['title', 'version']);

        return $node !== null ? ['title' => $node->title, 'version' => $node->version] : throw new Denied('hidden', 404);
    }

    /** @param array<string, mixed> $input */
    public function edit(SiteScope $scope, Viewer $viewer, string $id, int $version, array $input): int
    {
        $request = new ActionRequest('pages', 'edit', array_keys($input), $id);
        if ($request->fields === ['title']) {
            self::validateTitle($input['title']);
        }
        $write = function () use ($scope, $viewer, $request, $id, $version, $input): int {
            $this->authorize->handle($scope, $viewer, $request)->enforce();
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
            app(CurrentWorkScope::class)->assert($data, DB::connection());
            $key = $scope->key()->columns();
            // Keep the grant used by the final decision stable until the compare-and-set commits.
            app(SiteAccessGuard::class)->lockForWrite($scope, $data->principalId);
            $node = DB::table('sit_nodes')->where($key)->where('id', $id);
            $current = (clone $node)->lockForUpdate()->value('version');
            $this->authorize->handle($scope, $viewer, $request)->enforce();
            if ($current !== $version || $node->where('version', $version)->update(['title' => $input['title'], 'version' => $version + 1]) !== 1) {
                throw new Denied('conflict', 409);
            }

            return $version + 1;
        };
        // Stored work already owns its admission. Staff writes need one until commit or rollback.
        $dataContext = app(SiteDataContext::class);

        return DB::transaction(fn () => $dataContext->has()
            ? app(WorkScopeRunner::class)->run($dataContext->current(), $write)
            : $write());
    }

    public static function validateTitle(mixed $value): void
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255 || strpbrk($value, "<>\0") !== false) {
            throw new Denied('title', 422);
        }
    }
}
