<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/seo/audit', version: 'v2')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Audits published pages and redirects for missing SEO titles/descriptions, duplicate titles, and redirect chains.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    useOperationId: true,
)]
#[OperationSchema]
final readonly class AuditSeoOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.seo.audit';

    public function __construct(
        private ContextStateHolder $contexts,
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
        private RedirectManager $redirects,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {

        return $this->execute($this->contexts->require());
    }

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
    public function execute(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $manifest = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $issues = [];
        $pagesAudited = 0;
        $titlesSeen = [];

        if ($manifest instanceof Manifest) {
            foreach ($manifest->documents as $nodeId => $locales) {
                foreach ($locales as $locale => $revision) {
                    $rev = $this->documents->read(
                        $ctx,
                        new RevisionKey(new DocumentKey($ctx, $nodeId, $locale), $revision),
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
