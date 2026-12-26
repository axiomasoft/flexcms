<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queue;

use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\StoredWorkIssuer;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Data\Contracts\DataScopeCodec;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PrepareSiteWork
{
    public const string OWNER = 'sites.edit';

    public function handle(SiteScope $scope, Viewer $viewer, string $node, int $version, string $title): SiteJobPayload
    {
        if ($viewer->kind() !== ViewerKind::Staff) {
            throw new Denied('job');
        }
        app(Authorize::class)->handle($scope, $viewer, new ActionRequest('pages', 'edit', ['title'], $node))->enforce();
        NodeOperation::validateTitle($title);
        $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
        $job = [
            'id' => (string) Str::uuid7(), ...$scope->key()->columns(),
            'subject_id' => $data->principalId, 'subject_version' => $viewer->version, 'site_version' => $scope->version,
            'action' => 'pages.edit', 'node_id' => $node, 'expected_version' => $version, 'title' => $title,
        ];

        return DB::transaction(function () use ($data, $job, $scope): SiteJobPayload {
            // The issuer asserts the scope and pins admission until the intent commits.
            $proof = app(StoredWorkIssuer::class)->issue($data, self::OWNER, self::digest($job));
            DB::table('sit_work')->insert($job);

            return new SiteJobPayload($scope->key(), $job['id'], app(DataScopeCodec::class)->encode($data), $proof->seal);
        });
    }

    /** @param array<string, mixed> $job */
    public static function digest(array $job): string
    {
        ksort($job);

        return hash('sha256', json_encode($job, JSON_THROW_ON_ERROR));
    }
}
