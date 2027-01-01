<?php

declare(strict_types=1);

namespace Flex\Seo\Operations;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Seo\Repositories\SeoMetaRepository;
use RuntimeException;

/**
 * Updates SEO metadata with strict single-writer routing (K10, ADR-007):
 * - For `content.document`: delegates strictly to `SavePageSeoOperation` (writes `PageBody.seo`).
 * - For non-CMS entities: writes draft row into `seo_meta_revisions`.
 */
#[Operation(id: self::OPERATION_ID, mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, version: 'v2')]
final readonly class UpdateSeoMetaOperation
{
    public const string OPERATION_ID = 'seo.meta.update';

    public const string PERMISSION = 'seo.meta.edit';

    public function __construct(
        private SeoMetaRepository $repository,
        private AccessChecker $accessChecker,
        private ?SavePageSeoOperation $savePageSeo = null,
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
        Principal $actor,
        ?string $operationKey = null,
    ): array {
        $this->assertAuthorized($actor);
        $targetLocale = $locale !== '' ? $locale : $ctx->locale;

        if ($entityType === 'content.document') {
            if (! $this->savePageSeo instanceof SavePageSeoOperation) {
                throw new RuntimeException('SavePageSeoOperation is required to update SEO metadata for content.document.');
            }

            $seoFields = $this->mapToPageBodySeo($dirty);
            $result = $this->savePageSeo->execute(
                ctx: $ctx,
                documentId: $entityId,
                locale: $targetLocale,
                seoFields: $seoFields,
                expectedVersion: $expectedVersion,
                actor: $actor,
                operationKey: $operationKey,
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

    private function assertAuthorized(Principal $actor): void
    {
        if (! $this->accessChecker->allowed($actor, 'seo.meta', 'edit')) {
            throw new RuntimeException('Access denied: missing seo.meta.edit permission.', 403);
        }
    }
}
