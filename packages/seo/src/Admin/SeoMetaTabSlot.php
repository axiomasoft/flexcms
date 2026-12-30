<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Admin;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use FlexCMS\AdminKit\Components\MediaPickerField;
use FlexCMS\Content\Operations\SavePageSeoOperation;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Panels\Contracts\FormSlotHandler;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Data\SlotState;
use FlexCMS\Panels\Enums\SlotConsistency;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use Illuminate\Support\Facades\Auth;

/**
 * Atomic `FormSlotHandler` mounting the SEO tab into entity forms (`content.document.form.tabs`).
 * - `content.document`: reads/writes `PageBody.seo` via `packages/content` (`SavePageSeoOperation`).
 * - Non-CMS entities: reads/writes `seo_meta_revisions` via `SeoMetaRepository`.
 */
final class SeoMetaTabSlot implements FormSlotHandler
{
    public const string SLOT_ID = 'seo';

    public const string HOST_REGION = 'content.document.form.tabs';

    public function __construct(
        private readonly SeoMetaRepository $repository,
        private readonly UpdateSeoMetaOperation $updateOperation,
        private readonly ?SavePageSeoOperation $savePageSeo = null,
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

            $loaded = $this->savePageSeo->readDraftSeo($context->executionContext, $context->entityId, $locale);
            $seo = $loaded['seo'];

            return new SlotState(
                data: [
                    'metaTitle' => is_string($seo['title'] ?? null) ? $seo['title'] : null,
                    'metaDescription' => is_string($seo['description'] ?? null) ? $seo['description'] : null,
                    'canonicalUrl' => is_string($seo['canonical'] ?? null) ? $seo['canonical'] : null,
                    'ogImageId' => is_string($seo['ogImageId'] ?? null) ? $seo['ogImageId'] : null,
                    'robots' => is_string($seo['robots'] ?? null) ? $seo['robots'] : null,
                ],
                version: $loaded['version'],
            );
        }

        $record = $this->repository->findDraft(
            ctx: $context->executionContext,
            entityType: $context->entityType,
            entityId: $context->entityId,
            locale: $locale,
        );

        if ($record === null) {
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
        $actor = null;
        if (function_exists('app')) {
            $resolved = app()->bound(Principal::class) ? app(Principal::class) : null;
            if ($resolved instanceof Principal) {
                $actor = $resolved;
            } elseif (app()->bound('auth')) {
                $authUser = Auth::guard()->user();
                if ($authUser instanceof Principal) {
                    $actor = $authUser;
                }
            }
        }

        $this->updateOperation->handle(
            ctx: $context->executionContext,
            entityType: $context->entityType,
            entityId: $context->entityId,
            locale: $context->locale ?? $context->executionContext->locale,
            dirty: $dirty,
            expectedVersion: $expectedVersion,
            actor: $actor,
        );
    }

    public function consistency(): SlotConsistency
    {
        return SlotConsistency::Atomic;
    }
}
