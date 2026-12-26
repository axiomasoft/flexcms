<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queue;

use CoreX\Context\Contracts\StoredWorkRunner;
use CoreX\Context\Data\StoredWorkProof;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Exceptions\ScopeStale;
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Context\Laravel\WorkQueueHandlers;
use CoreX\Data\Contracts\DataScopeCodec;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RunSiteWork
{
    public function handle(SiteJobPayload $payload): int
    {
        try {
            return $this->execute($payload);
        } catch (Denied|ScopeContextMismatch|ScopeStale $failure) {
            logger()->notice('sites.queue.denied');
            throw $failure;
        }
    }

    private function execute(SiteJobPayload $payload): int
    {
        // The central envelope authenticates transport only. Exactly one tenant runner verifies the stored intent.
        if (app(WorkQueueHandlers::class)->mode(SiteJobPayload::class) !== 'central'
            || ! Str::isUuid($payload->reference) || app()->bound(SiteScope::class)) {
            throw new Denied('job');
        }
        $site = app(ResolveSite::class)->handle(SiteInput::registered($payload->site));
        $data = app(DataScopeCodec::class)->decode($payload->scope);
        $site->physical->assertScope($data);
        $job = DB::table('sit_work')->where($site->key()->columns())->where('id', $payload->reference)->first();
        if (! $job || $job->action !== 'pages.edit' || $job->site_version !== $site->version
            || $data->principalKind !== 'user' || $job->subject_id !== $data->principalId) {
            throw new Denied('job');
        }
        $proof = new StoredWorkProof(PrepareSiteWork::OWNER, PrepareSiteWork::digest((array) $job), $payload->seal);
        $user = app(SiteUserProvider::class)->member($site, $job->subject_id, $job->subject_version);
        app()->instance(SiteJobPayload::class, $payload);
        try {
            return app(WorkAuthentication::class)->run($user, fn () => app(SiteExecution::class)->frame($site, Viewer::authenticated($site), fn () =>
                    // Include the runner's final physical verification in the same transaction.
                    DB::transaction(fn () => app(StoredWorkRunner::class)->runStored($data, $proof, fn () => app(NodeOperation::class)->edit($site, Viewer::authenticated($site),
                        $job->node_id, $job->expected_version, ['title' => $job->title])
                    ))
            )
            );
        } finally {
            app()->forgetInstance(SiteJobPayload::class);
        }
    }
}
