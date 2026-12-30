<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Filament\ImpactPreviewSlideOver;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.release.impact',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Computes the unreleased document diff (added, updated, removed, unchanged) between current head and latest sealed revisions.',
)]
final readonly class InspectReleaseImpactOperation
{
    public const string OPERATION_ID = 'cms.release.impact';

    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
    ) {}

    /**
     * @return array{
     *     siteId: string,
     *     currentReleaseNo: ?int,
     *     added: int,
     *     updated: int,
     *     removed: int,
     *     unchanged: int,
     *     pendingCount: int,
     *     candidateRevisions: array<string, array<string, int>>
     * }
     */
    public function handle(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $base = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $baseDocs = $base instanceof Manifest ? $base->documents : [];
        $candidate = $baseDocs;

        foreach (ContentBridge::pageKeys($this->documents, $ctx) as $pageKey) {
            $latest = ContentBridge::latestRevisionNumber($this->documents, $ctx, $pageKey);
            if ($latest > 0) {
                $candidate[$pageKey->nodeId][$pageKey->locale] = $latest;
            }
        }

        $summary = ImpactPreviewSlideOver::summarize($baseDocs, $candidate);

        return [
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $head->releaseNo,
            'added' => $summary['added'],
            'updated' => $summary['updated'],
            'removed' => $summary['removed'],
            'unchanged' => $summary['unchanged'],
            'pendingCount' => $summary['pendingCount'],
            'candidateRevisions' => $candidate,
        ];
    }
}
