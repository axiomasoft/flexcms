<?php

declare(strict_types=1);

namespace Flex\Seo\Admin;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Flex\AdminKit\Components\MediaPickerField;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Panels\Contracts\FormSlotHandler;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotState;
use Flex\Panels\Enums\SlotConsistency;
use Flex\Seo\Data\SeoMetaRecord;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Flex\Seo\Repositories\SeoMetaRepository;
use RuntimeException;

/**
 * Atomic `FormSlotHandler` mounting the SEO tab into entity forms (`content.document.form.tabs`).
 * - `content.document`: reads/writes `PageBody.seo` via `packages/content` (`SavePageSeoOperation`).
 * - Non-CMS entities: reads/writes `seo_meta_revisions` via `SeoMetaRepository`.
 */
final readonly class SeoMetaTabSlot implements FormSlotHandler
{
    public const string SLOT_ID = 'seo';

    public const string HOST_REGION = 'content.document.form.tabs';

    /** @param Closure(): ?Principal $currentPrincipal */
    public function __construct(
        private SeoMetaRepository $repository,
        private UpdateSeoMetaOperation $updateOperation,
        private Closure $currentPrincipal,
        private ?SavePageSeoOperation $savePageSeo = null,
    ) {}

    /** @return list<mixed> */
    public function schema(SlotContext $context): array
    {
        $prefix = 'slots.'.$context->slotId.'.';

        return [
            TextInput::make($prefix.'metaTitle')
                ->label('SEO Title')
                ->maxLength(200),
            Textarea::make($prefix.'metaDescription')
                ->label('Meta Description')
                ->maxLength(2000),
            TextInput::make($prefix.'canonicalUrl')
                ->label('Canonical URL')
                ->maxLength(512),
            MediaPickerField::make($prefix.'ogImageId')
                ->label('OG Image')
                ->forScope($context->executionContext->scope)
                ->targetVisibility('public'),
            Select::make($prefix.'robots')
                ->label('Robots')
                ->options([
                    'index,follow' => 'index, follow',
                    'noindex,follow' => 'noindex, follow',
                    'index,nofollow' => 'index, nofollow',
                    'noindex,nofollow' => 'noindex, nofollow',
                ]),
        ];
    }

    public function hydrate(SlotContext $context): SlotState
    {
        $locale = $context->locale ?? $context->executionContext->locale;

        if ($context->entityType === 'content.document') {
            if (! $this->savePageSeo instanceof SavePageSeoOperation) {
                return new SlotState(data: [
                    'metaTitle' => null,
                    'metaDescription' => null,
                    'canonicalUrl' => null,
                    'ogImageId' => null,
                    'robots' => null,
                ], version: 0);
            }

            $snapshot = $context->hostData['pageSeo'] ?? null;
            if ($snapshot instanceof SlotState) {
                $seo = $snapshot->data;
                $version = $snapshot->version;
            } else {
                $loaded = $this->savePageSeo->readDraftSeo($context->executionContext, $context->entityId, $locale);
                $seo = $loaded['seo'];
                $version = $loaded['version'];
            }

            return new SlotState(
                data: [
                    'metaTitle' => is_string($seo['title'] ?? null) ? $seo['title'] : null,
                    'metaDescription' => is_string($seo['description'] ?? null) ? $seo['description'] : null,
                    'canonicalUrl' => is_string($seo['canonical'] ?? null) ? $seo['canonical'] : null,
                    'ogImageId' => is_string($seo['ogImageId'] ?? null) ? $seo['ogImageId'] : null,
                    'robots' => is_string($seo['robots'] ?? null) ? $seo['robots'] : null,
                ],
                version: $version,
            );
        }

        $record = $this->repository->findDraft(
            ctx: $context->executionContext,
            entityType: $context->entityType,
            entityId: $context->entityId,
            locale: $locale,
        );

        if (! $record instanceof SeoMetaRecord) {
            return new SlotState(
                data: [
                    'metaTitle' => null,
                    'metaDescription' => null,
                    'canonicalUrl' => null,
                    'ogImageId' => null,
                    'robots' => null,
                ],
                version: 0,
            );
        }

        return new SlotState(data: $record->toFormData(), version: $record->version);
    }

    /** @param array<string, mixed> $dirty */
    public function persist(SlotContext $context, array $dirty, int $expectedVersion): void
    {
        $actor = ($this->currentPrincipal)();
        if (! $actor instanceof Principal) {
            throw new RuntimeException('Access denied: authenticated principal is required.', 403);
        }

        $this->updateOperation->handle(
            ctx: $context->executionContext,
            entityType: $context->entityType,
            entityId: $context->entityId,
            locale: $context->locale ?? $context->executionContext->locale,
            dirty: $dirty,
            expectedVersion: $expectedVersion,
            actor: $actor,
            operationKey: is_string($context->hostData['seoOperationKey'] ?? null) ? $context->hostData['seoOperationKey'] : null,
        );
    }

    public function consistency(): SlotConsistency
    {
        return SlotConsistency::Atomic;
    }
}
