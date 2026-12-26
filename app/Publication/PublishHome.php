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
use FlexCMS\Delivery\Installation\Contracts\HomePublisher;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallPlan;
use FlexCMS\Delivery\Installation\RunStep;
use FlexCMS\Delivery\Installation\Step;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\Auth\SiteUser;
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
            $candidate = app(PreparePublication::class)->handle($site, $viewer,
                new ChangeSet(null, $revisions, release: $release), $plan->operation);
            $input = PublishInput::fromCandidate($candidate, $operation);
        }

        /** @var array<string, mixed> $result */
        $result = $this->steps->handle($plan, Step::Publication,
            static function () use ($site, $viewer, $input): void {
                InstallFailure::check($input instanceof PublishInput, 'publication_conflict');
                app(Publish::class)->handle($site, $viewer, $input);
            },
            function () use ($site, $operation, $revisions, $page, $release): array {
                $receipt = $this->generations->findReceiptByOperationKey($site, $operation);
                $head = $this->generations->head($site);
                $manifest = $this->generations->load($site, $head);
                $user = SiteUser::fromGuard();
                InstallFailure::check($user instanceof SiteUser && $receipt !== null && $manifest instanceof Manifest
                    && ($receipt['subject_id'] ?? null) === $user->principalId()
                    && ($receipt['generation'] ?? null) === 1 && $head->generation === 1 && $manifest->nodes === $revisions
                    && $manifest->release === $release && ($receipt['manifest_hash'] ?? null) === $manifest->manifestHash, 'publication_conflict');

                return $page + ['generation' => $head->generation, 'manifest' => $manifest->manifestHash, 'event' => $receipt['event_id'] ?? null];
            });

        return $result;
    }
}
