<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Filament\ImpactPreviewSlideOver;
use RuntimeException;

#[Operation(
    id: self::OPERATION_ID,
    method: 'GET',
    path: '/cms/releases/impact',
    ability: 'cms.document.read',
    mcp: true,
    mcpCategory: 'read',
    description: 'Computes the unreleased document diff (added, updated, removed, unchanged) between current head and latest sealed revisions.',
)]
final readonly class InspectReleaseImpactOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.release.impact';

    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }

        return $this->execute(app(ExecutionContext::class));
    }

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
    public function execute(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $base = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $baseDocs = $base instanceof Manifest ? $base->documents : [];
        $candidate = $baseDocs;

        foreach ($this->documents->pageKeys($ctx) as $pageKey) {
            $latest = $this->documents->latestRevisionNumber($ctx, $pageKey);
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
