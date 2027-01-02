<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Filament\ImpactPreviewSlideOver;
use Flex\Publication\Internal\DocumentNames;
use Flex\Publication\Internal\ReleaseDefaults;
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
        private ReleaseDefaults $defaults,
    ) {}

    /**
     * @return array{
     *     siteId: string,
     *     currentReleaseNo: ?int,
     *     theme: ?string,
     *     releaseId: ?string,
     *     canonicalDomain: ?string,
     *     supportedLocales: list<string>,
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

        $supportedLocales = $this->defaults->locales($ctx, $base);
        sort($supportedLocales, SORT_STRING);
        $enabledSet = array_fill_keys($supportedLocales, true);
        $latest = [];
        foreach ($this->documents->latestPageRevisions($ctx, sealedOnly: true) as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if (isset($enabledSet[$locale])) {
                    $latest[$nodeId][$locale] = $rev;
                }
            }
        }

        $candidate = DocumentNames::merge($this->documents, $ctx, $baseDocs, $latest);

        try {
            $canonicalDomain = $this->defaults->canonicalDomain($ctx, $base);
        } catch (PublicationException) {
            $canonicalDomain = null;
        }

        $summary = ImpactPreviewSlideOver::summarize($baseDocs, $candidate);

        return [
            'siteId' => $ctx->scope->scopeId,
            'currentReleaseNo' => $head->releaseNo,
            'theme' => $base?->theme,
            'releaseId' => $base?->release,
            'canonicalDomain' => $canonicalDomain,
            'supportedLocales' => $supportedLocales,
            'added' => $summary['added'],
            'updated' => $summary['updated'],
            'removed' => $summary['removed'],
            'unchanged' => $summary['unchanged'],
            'pendingCount' => $summary['pendingCount'],
            'candidateRevisions' => $candidate,
        ];
    }
}
