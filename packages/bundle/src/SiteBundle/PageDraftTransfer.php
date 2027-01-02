<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Flex\Access\Contracts\StaffPrincipal;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Data\PageCreation;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Illuminate\Support\Str;

/** Copies text from one immutable release. Never transports a file, placement or publication decision. */
final readonly class PageDraftTransfer
{
    public function __construct(
        private BundleAccess $access,
        private BundleJobRepository $jobs,
        private ReleaseRepository $releases,
        private DocumentManager $documents,
        private DocumentRepository $documentRepository,
        private SaveDraft $saveDraft,
        private PageMetadataInput $metadata,
    ) {}

    public function export(ExecutionContext $ctx, StaffPrincipal $actor, string $node): string
    {
        $this->access->assertExport($ctx, $actor);
        $head = $this->releases->head($ctx);
        $release = $head->releaseNo !== null ? $this->releases->load($ctx, $head) : null;
        $version = $release?->documents[$node][$ctx->locale] ?? null;
        $id = $this->documents->findByHandle($ctx, $node)['documentId'] ?? null;
        if (! $release instanceof Manifest || ! is_int($version) || ! is_string($id) || $release->manifestHash !== $head->manifestHash) {
            throw new BundleException('published_page_missing', 404);
        }

        $revision = $this->documentRepository->read($ctx, new RevisionKey(new DocumentKey($ctx, $id, $ctx->locale), $version));
        $body = $revision->body;
        if (Str::isUuid($node) && strtolower($node) !== $id) {
            throw new BundleException('ambiguous_page');
        }
        if (! $body instanceof PageBody || array_keys($body->slots) !== ['main']) {
            throw new BundleException('unsupported_page_layout');
        }
        $blocks = [];
        foreach ($body->slots['main']->placements as $block) {
            if ($block->type !== 'core.text-media' || $block->slots !== [] || $block->ref !== null) {
                throw new BundleException('unsupported_page_layout');
            }
            $shared = $block->preset === null ? [] : $this->section($ctx, $release, $block->preset);
            $values = ($release->lockedValues[$block->instance] ?? []) + $block->overrides + $shared + ($release->themeDefaults[$block->type] ?? []);
            $blocks[] = ['instance' => $block->instance, 'heading' => $values['heading'] ?? '', 'text' => $values['text'] ?? ''];
        }
        $json = BundleManifestV2::canonicalJson([
            'format' => PortablePage::FORMAT,
            'source' => $ctx->toScalarProjection(),
            'manifest' => $release->manifestHash,
            'release' => $release->releaseNo,
            'document' => $id,
            'node' => $node,
            'revision' => $version,
            'slug' => $body->slug,
            'title' => $body->seo['title'] ?? '',
            'description' => $body->seo['description'] ?? '',
            'blocks' => $blocks,
        ]);
        $page = PortablePage::decode($ctx, $json);
        PageCreation::fromArray($ctx, $page->metadata + ['operationKey' => 'export'], $this->metadata);
        if (($this->documents->findByHandle($ctx, $node)['documentId'] ?? null) !== $id || $this->releases->head($ctx)->manifestHash !== $release->manifestHash) {
            throw new BundleException('published_page_changed', 409);
        }
        $this->access->assertExport($ctx, $actor);

        return $json;
    }

    /** @return array<string, mixed> */
    private function section(ExecutionContext $ctx, Manifest $release, string $id): array
    {
        $version = $release->documents[$id][$ctx->locale] ?? throw new BundleException('unverified_section');
        $section = $this->documentRepository->read($ctx, new RevisionKey(new DocumentKey($ctx, $id, $ctx->locale), $version))->body;
        if (! $section instanceof SectionBody || isset($section->values['preset'])) {
            throw new BundleException('unsupported_section');
        }

        return $section->values;
    }

    /** Returns the new local page handle, including on an exact retry after a lost response. */
    public function import(ExecutionContext $ctx, StaffPrincipal $actor, string $json, string $approvedDigest, string $jobId): string
    {
        $this->access->assertImport($ctx, $actor, publish: false);
        if (! Str::isUuid($jobId) || strtolower($jobId) !== $jobId) {
            throw new BundleException('invalid_job_id');
        }
        if (! hash_equals(hash('sha256', $json), $approvedDigest)) {
            throw new BundleException('page_digest_mismatch', 409);
        }
        $page = PortablePage::decode($ctx, $json);
        $intent = hash('sha256', BundleManifestV2::canonicalJson([
            PortablePage::FORMAT, $ctx->toScalarProjection(), $actor->principalId(), $approvedDigest, $jobId,
        ]));

        return $this->jobs->db()->transaction(function () use ($ctx, $actor, $jobId, $page, $intent, $approvedDigest): string {
            $this->jobs->db()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['bundle-page/'.$jobId]);
            $job = $this->jobs->lockJob($jobId);
            $this->access->assertImport($ctx, $actor, publish: false);
            $creation = PageCreation::fromArray($ctx, $page->metadata + ['operationKey' => 'page-transfer-'.$jobId], $this->metadata);
            if ($job !== null) {
                $node = $job->report['node'] ?? null;
                $id = $job->report['document'] ?? null;
                if ($job->direction !== 'import' || $job->status !== 'completed' || $job->bundleSha256 !== $intent
                    || $job->installationId !== $ctx->installationId || $job->siteId !== $ctx->scope->scopeId
                    || ($job->report['digest'] ?? null) !== $approvedDigest || ($job->report['actor'] ?? null) !== $actor->principalId()
                    || $node !== $creation->key->nodeId || ! is_string($id) || ($this->documents->findByHandle($ctx, $node)['documentId'] ?? null) !== $id) {
                    throw new BundleException('idempotency_conflict', 409);
                }

                return $node;
            }

            $this->jobs->createJob($ctx, 'import', $intent, 'running', $jobId);
            $node = $creation->key->nodeId;
            $created = $this->documents->create($ctx, new NewDocument(
                handle: $node,
                kind: NodeKind::Page,
                locale: $ctx->locale,
                slug: $creation->body->slug,
                title: $page->metadata['title'],
            ));
            $initial = new DraftDocument(1, 1, NodeKind::Page, $creation->key, 0, null, $creation->body);
            $this->saveDraft->handle($ctx, $actor, new DraftPatch(
                $node, $ctx->locale, 0, 'core.text-media', 'page-text-'.$jobId, $page->operations,
            ), $initial);
            $this->access->assertImport($ctx, $actor, publish: false);
            $this->jobs->markCompleted($jobId, [
                'node' => $node, 'document' => $created['documentId'], 'digest' => $approvedDigest, 'actor' => $actor->principalId(),
            ]);

            return $node;
        });
    }
}
