<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.seo.audit',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Audits published pages and redirects for missing SEO titles/descriptions, duplicate titles, and redirect chains.',
)]
final readonly class AuditSeoOperation
{
    public const string OPERATION_ID = 'cms.seo.audit';

    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
        private RedirectManager $redirects,
    ) {}

    /**
     * @return array{
     *     siteId: string,
     *     releaseNo: ?int,
     *     pagesAudited: int,
     *     redirectsCount: int,
     *     issuesCount: int,
     *     issues: list<array{severity: string, code: string, target: string, message: string}>
     * }
     */
    public function handle(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $manifest = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $issues = [];
        $pagesAudited = 0;
        $titlesSeen = [];

        if ($manifest instanceof Manifest) {
            foreach ($manifest->documents as $nodeId => $locales) {
                foreach ($locales as $locale => $revision) {
                    $rev = ContentBridge::readRevision(
                        $this->documents,
                        $ctx,
                        new RevisionKey(ContentBridge::documentKey($ctx, $nodeId, $locale), $revision),
                    );
                    if (! $rev->body instanceof PageBody) {
                        continue;
                    }
                    $pagesAudited++;
                    $seo = $rev->body->seo;
                    $title = is_string($seo['title'] ?? null) ? trim($seo['title']) : '';
                    $description = is_string($seo['description'] ?? null) ? trim($seo['description']) : '';

                    if ($title === '') {
                        $issues[] = [
                            'severity' => 'error',
                            'code' => 'missing_title',
                            'target' => "{$nodeId}:{$locale}",
                            'message' => 'Page is missing an SEO title.',
                        ];
                    } else {
                        $titleKey = strtolower($locale.'|'.$title);
                        if (isset($titlesSeen[$titleKey])) {
                            $issues[] = [
                                'severity' => 'warning',
                                'code' => 'duplicate_title',
                                'target' => "{$nodeId}:{$locale}",
                                'message' => "Duplicate SEO title shared with '{$titlesSeen[$titleKey]}'.",
                            ];
                        } else {
                            $titlesSeen[$titleKey] = "{$nodeId}:{$locale}";
                        }
                        if (mb_strlen($title) > 70) {
                            $issues[] = [
                                'severity' => 'warning',
                                'code' => 'title_too_long',
                                'target' => "{$nodeId}:{$locale}",
                                'message' => 'SEO title exceeds recommended 70 characters.',
                            ];
                        }
                    }

                    if ($description === '') {
                        $issues[] = [
                            'severity' => 'warning',
                            'code' => 'missing_description',
                            'target' => "{$nodeId}:{$locale}",
                            'message' => 'Page is missing a meta description.',
                        ];
                    }
                }
            }
        }

        $allRedirects = $this->redirects->all($ctx);
        $sourceMap = [];
        foreach ($allRedirects as $redir) {
            if ($redir['active']) {
                $sourceMap[$redir['locale'].'|'.$redir['sourcePath']] = $redir['targetPath'];
            }
        }
        foreach ($allRedirects as $redir) {
            if (! $redir['active'] || $redir['statusCode'] === 410) {
                continue;
            }
            $nextKey = $redir['locale'].'|'.$redir['targetPath'];
            if (isset($sourceMap[$nextKey])) {
                $issues[] = [
                    'severity' => 'warning',
                    'code' => 'redirect_chain',
                    'target' => $redir['sourcePath'],
                    'message' => "Redirect '{$redir['sourcePath']}' -> '{$redir['targetPath']}' chains to '{$sourceMap[$nextKey]}'.",
                ];
            }
        }

        return [
            'siteId' => $ctx->scope->scopeId,
            'releaseNo' => $head->releaseNo,
            'pagesAudited' => $pagesAudited,
            'redirectsCount' => count($allRedirects),
            'issuesCount' => count($issues),
            'issues' => $issues,
        ];
    }
}
