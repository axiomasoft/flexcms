<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Operations;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Operations\SavePageSeoOperation;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use RuntimeException;

/**
 * Updates SEO metadata with strict single-writer routing (K10, ADR-007):
 * - For `content.document`: delegates strictly to `SavePageSeoOperation` (writes `PageBody.seo`).
 * - For non-CMS entities: writes draft row into `seo_meta_revisions`.
 */
final readonly class UpdateSeoMetaOperation
{
    public const string OPERATION_ID = 'seo.meta.update';

    public const string PERMISSION = 'seo.meta.edit';

    public function __construct(
        private SeoMetaRepository $repository,
        private ?SavePageSeoOperation $savePageSeo = null,
        private ?AccessChecker $accessChecker = null,
    ) {}

    /**
     * @param  array<string, mixed>  $dirty
     * @return array{entityType: string, entityId: string, locale: string, version: int, source: string}
     */
    public function handle(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        string $locale,
        array $dirty,
        int $expectedVersion,
        ?Principal $actor = null,
    ): array {
        $this->assertAuthorized($actor);
        $targetLocale = $locale !== '' ? $locale : $ctx->locale;

        if ($entityType === 'content.document') {
            if (! $this->savePageSeo instanceof SavePageSeoOperation) {
                throw new RuntimeException('SavePageSeoOperation is required to update SEO metadata for content.document.');
            }

            $seoFields = $this->mapToPageBodySeo($dirty);
            $result = $this->savePageSeo->handle(
                ctx: $ctx,
                documentId: $entityId,
                locale: $targetLocale,
                seoFields: $seoFields,
                expectedVersion: $expectedVersion,
                actor: $actor,
            );

            return [
                'entityType' => $entityType,
                'entityId' => $result['documentId'],
                'locale' => $result['locale'],
                'version' => $result['version'],
                'source' => 'page_body',
            ];
        }

        $record = $this->repository->saveDraft(
            ctx: $ctx,
            entityType: $entityType,
            entityId: $entityId,
            locale: $targetLocale,
            data: $dirty,
            expectedVersion: $expectedVersion,
        );

        return [
            'entityType' => $record->entityType,
            'entityId' => $record->entityId,
            'locale' => $record->locale,
            'version' => $record->version,
            'source' => 'seo_meta_revisions',
        ];
    }

    /**
     * @param  array<string, mixed>  $dirty
     * @return array<string, mixed>
     */
    private function mapToPageBodySeo(array $dirty): array
    {
        $map = [
            'metaTitle' => 'title',
            'title' => 'title',
            'metaDescription' => 'description',
            'description' => 'description',
            'canonicalUrl' => 'canonical',
            'canonical' => 'canonical',
            'ogImageId' => 'ogImageId',
            'ogImage' => 'ogImage',
            'robots' => 'robots',
            'index' => 'index',
        ];

        $out = [];
        foreach ($dirty as $key => $value) {
            if (isset($map[$key])) {
                $out[$map[$key]] = $value;
            }
        }

        return $out;
    }

    private function assertAuthorized(?Principal $actor): void
    {
        if (! $this->accessChecker instanceof AccessChecker) {
            return;
        }
        if (! $actor instanceof Principal || ! $this->accessChecker->allowed($actor, 'seo.meta', 'edit')) {
            throw new RuntimeException('Access denied: missing seo.meta.edit permission.', 403);
        }
    }
}
