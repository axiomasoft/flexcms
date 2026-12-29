<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PrepareRelease;
use FlexCMS\Publication\PublishRelease;
use FlexCMS\Setup\Contracts\HomePublisher;
use FlexCMS\Setup\InstallFailure;
use FlexCMS\Setup\InstallPlan;
use FlexCMS\Setup\RunStep;
use FlexCMS\Setup\Step;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

final readonly class PublishHome implements HomePublisher
{
    public function __construct(
        private RunStep $steps,
        private DocumentRepository $documents,
        private ReleaseRepository $generations,
    ) {}

    public function handle(InstallPlan $plan, SiteScope $site, Viewer $viewer): array
    {
        $release = $plan->intent->state->desiredRelease;
        $page = $this->steps->handle($plan, Step::Page, function () use ($plan, $site, $viewer, $release): void {
            InstallFailure::check($this->documents->pageKeys($site) === [], 'unowned_effect');
            $node = app(CreatePage::class)->handle($site, $viewer, fn (): array => [
                'operationKey' => $plan->operation.'/home', 'slug' => 'home', 'title' => 'Главная', 'index' => true,
            ]);
            $draft = app(SaveDraft::class)->handle($site, $viewer, new DraftPatch(
                $node, $site->locale, 1, $release, $plan->operation.'/welcome', [[
                    'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
                    'variant' => 'default', 'overrides' => ['heading' => 'Добро пожаловать', 'text' => 'Здесь будет ваша первая страница.'],
                ]],
            ));
            app(SealRevision::class)->handle($site, $viewer, new SealRequest($node, $site->locale, $draft->version));
        }, function () use ($site): array {
            $keys = $this->documents->pageKeys($site);
            InstallFailure::check(count($keys) === 1 && $keys[0]->locale === $site->locale, 'page_conflict');
            $revision = $this->documents->read($site, new RevisionKey($keys[0], 1));
            $user = SiteUser::fromGuard();
            InstallFailure::check($user instanceof SiteUser && $revision->authorId === $user->principalId()
                && $revision->body instanceof PageBody && $revision->body->slug === 'home', 'page_conflict');

            return ['node' => $keys[0]->nodeId, 'revision' => 1, 'hash' => $revision->documentHash];
        });

        $nodeId = $page['node'];
        $revisionNumber = $page['revision'];
        InstallFailure::check(is_string($nodeId) && is_int($revisionNumber), 'page_conflict');
        $revisions = [$nodeId => [$site->locale => $revisionNumber]];
        $operation = $plan->operation.'/publish';
        // Preparation reads the committed revision outside the publication transaction.
        $input = null;
        if (! isset($this->steps->history($plan)['publication'])) {
            $candidate = app(PrepareRelease::class)->handle($site, $viewer,
                new ChangeSet(null, $revisions, release: $release), $plan->operation);
            $input = PublishInput::fromCandidate($candidate, $plan->operation.'/publish');
        }

        /** @var array<string, mixed> $result */
        $result = $this->steps->handle($plan, Step::Publication,
            static function () use ($site, $viewer, $input): void {
                InstallFailure::check($input instanceof PublishInput, 'publication_conflict');
                app(PublishRelease::class)->handle($site, $viewer, $input);
            },
            function () use ($site, $operation, $revisions, $page, $release): array {
                $receipt = $this->generations->findReceiptByOperationKey($site, $operation);
                $head = $this->generations->head($site);
                $manifest = $this->generations->load($site, $head);
                $user = SiteUser::fromGuard();
                InstallFailure::check($user instanceof SiteUser && $receipt !== null && $manifest instanceof Manifest
                    && ($receipt['subject_id'] ?? null) === $user->principalId()
                    && ($receipt['release_no'] ?? null) === 1 && $head->releaseNo === 1 && $manifest->documents === $revisions
                    && $manifest->release === $release && ($receipt['manifest_hash'] ?? null) === $manifest->manifestHash, 'publication_conflict');

                return $page + ['generation' => $head->releaseNo, 'manifest' => $manifest->manifestHash, 'event' => $receipt['event_id'] ?? null];
            });

        return $result;
    }
}
