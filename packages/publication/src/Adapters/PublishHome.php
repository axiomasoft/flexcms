<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\CreatePage;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublishRelease;
use Flex\Setup\Contracts\HomePublisher;
use Flex\Setup\Data\PublishedHome;
use Flex\Setup\InstallFailure;
use Flex\Setup\InstallPlan;
use Flex\Setup\RunStep;
use Flex\Setup\Step;

final readonly class PublishHome implements HomePublisher
{
    public function __construct(
        private RunStep $steps,
        private DocumentRepository $documents,
        private ReleaseRepository $generations,
        private CreatePage $createPage,
        private SaveDraft $saveDraft,
        private SealRevision $sealRevision,
        private PrepareRelease $prepareRelease,
        private PublishRelease $publishRelease,
    ) {}

    public function handle(InstallPlan $plan, ExecutionContext $site, Principal $viewer): PublishedHome
    {
        $release = $plan->intent->state->desiredRelease;
        $page = $this->steps->handle($plan, Step::Page, function () use ($plan, $site, $viewer, $release): void {
            InstallFailure::check($this->documents->latestPageRevisions($site) === [], 'unowned_effect');
            $node = $this->createPage->handle($site, $viewer, fn (): array => [
                'operationKey' => $plan->operation.'/home', 'slug' => 'home', 'title' => 'Главная', 'index' => true,
            ]);
            $draft = $this->saveDraft->handle($site, $viewer, new DraftPatch(
                $node, $site->locale, 1, $release, $plan->operation.'/welcome', [[
                    'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
                    'variant' => 'default', 'overrides' => ['heading' => 'Добро пожаловать', 'text' => 'Здесь будет ваша первая страница.'],
                ]],
            ));
            $this->sealRevision->handle($site, $viewer, new SealRequest($node, $site->locale, $draft->version));
        }, function () use ($site, $viewer): array {
            $pages = $this->documents->latestPageRevisions($site);
            $node = (string) array_key_first($pages);
            InstallFailure::check(count($pages) === 1 && array_keys($pages[$node]) === [$site->locale], 'page_conflict');
            $revision = $this->documents->read($site, new RevisionKey(new DocumentKey($site, $node, $site->locale), 1));
            InstallFailure::check($revision->authorId === $viewer->principalId()
                && $revision->body instanceof PageBody && $revision->body->slug === 'home', 'page_conflict');

            return ['node' => $node, 'revision' => 1, 'hash' => $revision->documentHash];
        });

        $nodeId = $page['node'];
        $revisionNumber = $page['revision'];
        InstallFailure::check(is_string($nodeId) && is_int($revisionNumber), 'page_conflict');
        $revisions = [$nodeId => [$site->locale => $revisionNumber]];
        $operation = $plan->operation.'/publish';
        $input = null;
        if (! isset($this->steps->history($plan)['publication'])) {
            $candidate = $this->prepareRelease->handle($site, $viewer,
                new ChangeSet(null, $revisions, release: $release, canonicalDomain: $plan->intent->receipt->domain), $plan->operation);
            $input = PublishInput::fromCandidate($candidate, $plan->operation.'/publish');
        }

        /** @var array<string, mixed> $result */
        $result = $this->steps->handle($plan, Step::Publication,
            function () use ($site, $viewer, $input): void {
                InstallFailure::check($input instanceof PublishInput, 'publication_conflict');
                $this->publishRelease->handle($site, $viewer, $input);
            },
            function () use ($site, $viewer, $operation, $revisions, $page, $release): array {
                $receipt = $this->generations->findReceiptByOperationKey($site, $operation);
                $head = $this->generations->head($site);
                $manifest = $this->generations->load($site, $head);
                InstallFailure::check($receipt !== null && $manifest instanceof Manifest
                    && ($receipt['subject_id'] ?? null) === $viewer->principalId()
                    && ($receipt['release_no'] ?? null) === 1 && $head->releaseNo === 1 && $manifest->documents === $revisions
                    && $manifest->release === $release && ($receipt['manifest_hash'] ?? null) === $manifest->manifestHash, 'publication_conflict');

                return $page + ['generation' => $head->releaseNo, 'manifest' => $manifest->manifestHash, 'event' => $receipt['event_id'] ?? null];
            });

        $generation = $result['generation'] ?? null;
        InstallFailure::check(is_int($generation), 'publication_conflict');

        return new PublishedHome($nodeId, $revisionNumber, $generation);
    }
}
