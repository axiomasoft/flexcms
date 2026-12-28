<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use Closure;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/** Creates Content's node and first draft under one admission and transaction. */
final readonly class CreatePage
{
    public function __construct(
        private DocumentRows $rows,
        private SaveDraft $saveDraft,
        private BlockRegistry $registry,
        private ContentAuthorizer $authorizer,
        private PageConsumers $consumers,
    ) {}

    /**
     * Payload is read only after scope, principal and write authorization.
     *
     * @param  Closure(): array<string, mixed>  $input
     */
    public function handle(SiteScope $scope, Viewer $viewer, Closure $input): string
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'write');

        return DB::transaction(fn (): string => app(WorkScopeRunner::class)->run(app(SiteDataContext::class)->current(), function () use ($scope, $viewer, $input): string {
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write');
            $payload = $input();
            foreach (array_keys($payload) as $field) {
                if (! in_array($field, ['operationKey', 'locale', 'title', 'slug', 'description', 'index'], true)) {
                    throw new ContentException('unknown_field', 422, 'Unknown creation field.');
                }
            }
            $operationKey = $payload['operationKey'] ?? null;
            if (! is_string($operationKey) || trim($operationKey) === '' || strlen($operationKey) > 128) {
                throw new ContentException('invalid_operation_key', 422, 'A repeat key of 1..128 bytes is required.');
            }
            $locale = $payload['locale'] ?? $scope->locale;
            if (! is_string($locale)) {
                throw new ContentException('invalid_locale', 422, 'Language must be a string.');
            }
            // Scope and key determine the ID, never client-supplied nodeId or current payload.
            $nodeId = 'page-'.hash('sha256', $scope->installationId.'/'.$scope->siteId.'/'.$operationKey);
            $key = new DocumentKey($scope, $nodeId, $locale);
            $metadata = app(Editing\PageMetadataInput::class)->validate([
                'slug' => $payload['slug'] ?? null,
                'seo' => ['title' => $payload['title'] ?? null, 'description' => $payload['description'] ?? '', 'index' => $payload['index'] ?? false],
            ]);
            $body = PageBody::fromArray([
                'slug' => $metadata['slug'],
                'seo' => $metadata['seo'],
                'slots' => ['main' => []],
            ]);
            if (trim($body->seo['title']) === '') {
                throw new ContentException('invalid_title', 422, 'Page title is required.');
            }
            $hash = hash('sha256', json_encode([$locale, $body->slug, $body->seo], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->rows->lockCreation($scope, $nodeId);
            $creation = $this->rows->creation($scope, $nodeId);
            if ($creation !== null) {
                if ($creation['author'] !== $principal->principalId() || ! hash_equals($creation['inputHash'], $hash)) {
                    throw new ContentException('idempotency_conflict', 409, 'Repeat key was used for another input or author.');
                }
                $this->consumers->register($scope, $viewer, $nodeId);

                return $nodeId;
            }
            if ($this->rows->findNode($scope, $nodeId) !== null) {
                throw new ContentException('idempotency_conflict', 409, 'Creation identity has no matching receipt.');
            }
            $this->rows->createNode($scope, $nodeId, NodeKind::Page);
            $initial = new DraftDocument(1, 1, NodeKind::Page, $key, 0, null, $body);
            $this->saveDraft->handle($scope, $viewer,
                new DraftPatch($nodeId, $locale, 0, $this->registry->releaseId, $operationKey, []), $initial);
            // Sites owns a technical policy consumer; the SEO title stays in Content.
            $this->consumers->register($scope, $viewer, $nodeId);
            $this->rows->rememberCreation($scope, $key, $principal->principalId(), $hash);

            return $nodeId;
        }));
    }
}
