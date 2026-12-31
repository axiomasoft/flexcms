<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Filament\ImpactPreviewSlideOver;
use Flex\Publication\Internal\ContentBridge;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Attributes\ToolAnnotations;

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
