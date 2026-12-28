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
        if ($job === null || $job->action !== 'pages.edit' || $job->site_version !== $site->version
            || $data->principalKind !== 'user' || $job->subject_id !== $data->principalId
            || ! is_int($job->subject_version) || ! is_string($job->node_id) || ! is_int($job->expected_version)) {
            throw new Denied('job');
        }
        $subjectId = $job->subject_id;
        $subjectVersion = $job->subject_version;
        $nodeId = $job->node_id;
        $expectedVersion = $job->expected_version;
        $title = $job->title;
        $jobArray = [];
        foreach (get_object_vars($job) as $column => $value) {
            if (is_string($column)) {
                $jobArray[$column] = $value;
            }
        }
        $proof = new StoredWorkProof(PrepareSiteWork::OWNER, PrepareSiteWork::digest($jobArray), $payload->seal);
        $user = app(SiteUserProvider::class)->member($site, $subjectId, $subjectVersion);
        app()->instance(SiteJobPayload::class, $payload);
        try {
            return app(WorkAuthentication::class)->run($user, static fn (): int => app(SiteExecution::class)->frame($site, Viewer::authenticated($site), static fn (): int =>
                    // Include the runner's final physical verification in the same transaction.
                    DB::transaction(static fn (): int => app(StoredWorkRunner::class)->runStored($data, $proof, static fn (): int => app(NodeOperation::class)->edit($site, Viewer::authenticated($site),
                        $nodeId, $expectedVersion, ['title' => $title])
                    ))
            )
            );
        } finally {
            app()->forgetInstance(SiteJobPayload::class);
        }
    }
}
