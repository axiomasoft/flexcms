<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Content\{CreatePage, SaveDraft, SealRequest, SealRevision};
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\{PreparePublication, Publish};
use FlexCMS\Publication\Data\{ChangeSet, PublishInput};
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Sites\{SiteScope, Viewer};

final readonly class PublishHome
{
    public function __construct(private RunStep $steps, private DocumentRows $documents, private GenerationRows $generations) {}

    public function handle(InstallPlan $plan, SiteScope $site, Viewer $viewer): array
    {
        $release = $plan->intent->state->desiredRelease;
        $page = $this->steps->handle($plan, Step::Page, function () use ($plan, $site, $viewer, $release) {
            InstallFailure::check($this->documents->pageKeys($site) === [], 'unowned_effect');
            $node = app(CreatePage::class)->handle($site, $viewer, fn () => [
                'operationKey'=>$plan->operation.'/home', 'slug'=>'home', 'title'=>'Главная', 'index'=>true,
            ]);
            $draft = app(SaveDraft::class)->handle($site, $viewer, new DraftPatch(
                $node, $site->locale, 1, $release, $plan->operation.'/welcome', [[
                    'op'=>'add', 'slot'=>'main', 'instance'=>'welcome', 'type'=>'core.text-media',
                    'variant'=>'default', 'overrides'=>['heading'=>'Добро пожаловать', 'text'=>'Здесь будет ваша первая страница.'],
                ]],
            ));
            app(SealRevision::class)->handle($site, $viewer, new SealRequest($node, $site->locale, $draft->version));
        }, function () use ($site) {
            $keys = $this->documents->pageKeys($site);
            InstallFailure::check(count($keys) === 1 && $keys[0]->locale === $site->locale, 'page_conflict');
            $revision = $this->documents->read($site, new RevisionKey($keys[0], 1));
            InstallFailure::check($revision->authorId === auth()->user()->principalId()
                && $revision->body->slug === 'home', 'page_conflict');
            return ['node'=>$keys[0]->nodeId, 'revision'=>1, 'hash'=>$revision->documentHash];
        });

        $revisions = [$page['node']=>[$site->locale=>$page['revision']]];
        $operation = $plan->operation.'/publish';
        // Preparation reads the committed revision outside the publication transaction.
        $input = null;
        if (!isset($this->steps->history($plan)['publication'])) {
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
                return $page + ['generation'=>$head->generation, 'manifest'=>$manifest->manifestHash, 'event'=>$receipt['event_id']];
            });
    }
}
