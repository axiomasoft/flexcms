<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Delivery\Installation\Contracts\HomePublisher;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallPlan;
use FlexCMS\Delivery\Installation\RunStep;
use FlexCMS\Delivery\Installation\Step;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

final readonly class PublishHome implements HomePublisher
{
    public function __construct(
        private RunStep $steps,
        private DocumentRepository $documents,
        private GenerationRepository $generations,
    ) {}

    public function handle(InstallPlan $plan, SiteScope $site, Viewer $viewer): array
    {
        $release = $plan->intent->state->desiredRelease;
        $page = $this->steps->handle($plan, Step::Page, function () use ($plan, $site, $viewer, $release) {
            InstallFailure::check($this->documents->pageKeys($site) === [], 'unowned_effect');
            $node = app(CreatePage::class)->handle($site, $viewer, fn () => [
                'operationKey' => $plan->operation.'/home', 'slug' => 'home', 'title' => 'Главная', 'index' => true,
            ]);
            $draft = app(SaveDraft::class)->handle($site, $viewer, new DraftPatch(
                $node, $site->locale, 1, $release, $plan->operation.'/welcome', [[
                    'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
                    'variant' => 'default', 'overrides' => ['heading' => 'Добро пожаловать', 'text' => 'Здесь будет ваша первая страница.'],
                ]],
            ));
            app(SealRevision::class)->handle($site, $viewer, new SealRequest($node, $site->locale, $draft->version));
        }, function () use ($site) {
            $keys = $this->documents->pageKeys($site);
            InstallFailure::check(count($keys) === 1 && $keys[0]->locale === $site->locale, 'page_conflict');
            $revision = $this->documents->read($site, new RevisionKey($keys[0], 1));
            InstallFailure::check($revision->authorId === auth()->user()->principalId()
                && $revision->body->slug === 'home', 'page_conflict');

            return ['node' => $keys[0]->nodeId, 'revision' => 1, 'hash' => $revision->documentHash];
        });

        $revisions = [$page['node'] => [$site->locale => $page['revision']]];
        $operation = $plan->operation.'/publish';
        // Preparation reads the committed revision outside the publication transaction.
        $input = null;
        if (! isset($this->steps->history($plan)['publication'])) {
            $candidate = app(PreparePublication::class)->handle($site, $viewer,
                new ChangeSet(null, $revisions, release: $release), $plan->operation);
            $input = PublishInput::fromCandidate($candidate, $operation);
        }

        return $this->steps->handle($plan, Step::Publication,
            fn () => app(Publish::class)->handle($site, $viewer, $input),
            function () use ($site, $operation, $revisions, $page, $release) {
                $receipt = $this->generations->findReceiptByOperationKey($site, $operation);
                $head = $this->generations->head($site);
                $manifest = $this->generations->load($site, $head);
                InstallFailure::check($receipt && $receipt['subject_id'] === auth()->user()->principalId()
                    && $receipt['generation'] === 1 && $head->generation === 1 && $manifest->nodes === $revisions
                    && $manifest->release === $release && $receipt['manifest_hash'] === $manifest->manifestHash, 'publication_conflict');

                return $page + ['generation' => $head->generation, 'manifest' => $manifest->manifestHash, 'event' => $receipt['event_id']];
            });
    }
}
