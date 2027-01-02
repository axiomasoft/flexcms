<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Filament\ImpactPreviewSlideOver;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/releases/impact')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Computes the unreleased document diff (added, updated, removed, unchanged) between current head and latest sealed revisions.')]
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
     *     theme: ?string,
     *     releaseId: ?string,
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

        foreach ($this->documents->latestPageRevisions($ctx, sealedOnly: true) as $nodeId => $locales) {
            $candidate[$nodeId] = $locales + ($candidate[$nodeId] ?? []);
        }

        $summary = ImpactPreviewSlideOver::summarize($baseDocs, $candidate);

        return [
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $head->releaseNo,
            'theme' => $base?->theme,
            'releaseId' => $base?->release,
            'added' => $summary['added'],
            'updated' => $summary['updated'],
            'removed' => $summary['removed'],
            'unchanged' => $summary['unchanged'],
            'pendingCount' => $summary['pendingCount'],
            'candidateRevisions' => $candidate,
        ];
    }
}
