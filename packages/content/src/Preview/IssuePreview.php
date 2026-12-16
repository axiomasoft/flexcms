<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use DateInterval;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Editing\FieldSchemaValidator;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use stdClass;
use Studio\Pickup\Queries\RecordSnapshot;

/**
 * Issues short-lived, single-session authorized preview tickets and server-side opaque marker maps.
 * Public rendering NEVER receives markers, tickets, or internal studio paths.
 */
final class IssuePreview
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private readonly DocumentRows $rows,
        private readonly BlockRegistry $registry,
        private readonly PreviewTicketStore $tickets,
        private readonly RenderPage $renderer = new RenderPage(),
        private readonly ResolveField $resolveField = new ResolveField(),
        private readonly ContentAuthorizer $authorizer = new ContentAuthorizer(),
        private readonly int $ttlSeconds = 300,
    ) {}

    /**
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock
     * @param list<string> $hiddenInstances
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        DraftVersion $draftVersion,
        string $sessionId = 'default-session',
        array $sharedSections = [],
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
        ?RecordSnapshot $pickupSnapshot = null,
        array $hiddenInstances = [],
        ?string $allowedOrigin = null,
    ): PreviewTicket {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'preview', $draftVersion->nodeId);

        $docKey = new DocumentKey($scope, $draftVersion->nodeId, $draftVersion->locale);
        $draft = $this->rows->readDraft($scope, $docKey);
        if ($draft === null) {
            throw new ContentException('hidden', 404, "Draft '{$draftVersion->nodeId}' not found.");
        }
        if ($draft->version !== $draftVersion->version) {
            throw new ContentException(
                'stale_draft',
                409,
                'Draft version changed before issuing preview.',
                [['field' => $draftVersion->nodeId, 'code' => 'version_mismatch']],
            );
        }

        $hiddenSet = array_fill_keys($hiddenInstances, true);
        $markers = [];
        $opaqueTokens = [];
        $previewBlocks = [];
        $renderedFragments = [];
        $layerTrace = [];

        if ($draft->body instanceof PageBody) {
            foreach ($draft->body->slots as $slotName => $slot) {
                foreach ($slot->placements as $placement) {
                    if (isset($hiddenSet[$placement->instance])) {
                        continue;
                    }

                    $viewData = $this->buildBlockViewData(
                        $placement,
                        $sharedSections,
                        $lockedValuesByInstance[$placement->instance] ?? [],
                        $themeDefaultsByBlock[$placement->type] ?? [],
                        $pickupSnapshot,
                    );

                    $blockPresentation = new BlockPresentation(
                        instanceId: $placement->instance,
                        blockKey: $placement->type,
                        variant: $placement->variant,
                        slot: $slotName,
                        viewData: $viewData,
                    );
                    $previewBlocks[] = $blockPresentation;

                    // Render single block through real T08 RenderPage to preserve exact theme/project override behavior.
                    $singlePage = new PagePresentation(
                        pageId: $draft->key->nodeId,
                        theme: $draftVersion->theme,
                        blocks: [$blockPresentation],
                        registry: $this->registry,
                    );
                    $rendered = $this->renderer->handle(
                        new SiteContext($draftVersion->siteAlias ?? $scope->siteId),
                        $singlePage,
                        RenderMode::Preview,
                    );
                    $blockHtml = $this->disableLiveActions($rendered->html);
                    $layerTrace[] = $rendered->trace[0] ?? [];

                    $blockMarkers = $this->registerPlacementMarkers(
                        scope: $scope,
                        draft: $draft,
                        slotName: $slotName,
                        instanceChain: [$placement->instance],
                        placement: $placement,
                        sharedSections: $sharedSections,
                        lockedValues: $lockedValuesByInstance[$placement->instance] ?? [],
                        themeDefaults: $themeDefaultsByBlock[$placement->type] ?? [],
                        pickupSnapshot: $pickupSnapshot,
                        markers: $markers,
                        opaqueTokens: $opaqueTokens,
                    );

                    $primaryRef = $blockMarkers['primary'] ?? '';
                    $itemAttrs = [];
                    foreach ($blockMarkers['items'] ?? [] as $itemKey => $itemRef) {
                        $itemAttrs[] = sprintf(
                            '<span data-flex-item-ref="%s" data-flex-item-key="%s" hidden></span>',
                            htmlspecialchars($itemRef, ENT_QUOTES, 'UTF-8'),
                            htmlspecialchars($itemKey, ENT_QUOTES, 'UTF-8'),
                        );
                    }

                    $renderedFragments[] = sprintf(
                        '<div data-flex-preview-ref="%s">%s%s</div>',
                        htmlspecialchars($primaryRef, ENT_QUOTES, 'UTF-8'),
                        $blockHtml,
                        implode('', $itemAttrs),
                    );
                }
            }
        }

        $now = $this->tickets->now();
        $expiresAt = $now->add(new DateInterval('PT'.$this->ttlSeconds.'S'));
        $token = bin2hex(random_bytes(24));
        $previewHtml = sprintf(
            "<!doctype html><html lang=\"%s\"><head><meta name=\"robots\" content=\"noindex, nofollow\"></head><body data-preview=\"1\">\n%s\n</body></html>",
            htmlspecialchars($draft->key->locale, ENT_QUOTES, 'UTF-8'),
            implode("\n", $renderedFragments),
        );

        $this->tickets->put($token, [
            'token' => $token,
            'sessionId' => $sessionId,
            'subjectId' => $principal->principalId(),
            'subjectVersion' => $principal->version,
            'installationId' => $scope->installationId,
            'siteId' => $scope->siteId,
            'siteVersion' => $scope->version,
            'restoreEpoch' => $scope->physical->restoreEpoch,
            'locale' => $draft->key->locale,
            'nodeId' => $draft->key->nodeId,
            'draftVersion' => $draft->version,
            'baseRevision' => $draft->baseRevision,
            'releaseId' => $this->registry->releaseId,
            'schemaHash' => $this->registry->checksum,
            'issuedAt' => $now,
            'expiresAt' => $expiresAt,
            'consumed' => false,
            'allowedOrigin' => $allowedOrigin,
            'markers' => $markers,
            'html' => $previewHtml,
        ]);

        return new PreviewTicket(
            token: $token,
            nodeId: $draft->key->nodeId,
            locale: $draft->key->locale,
            draftVersion: $draft->version,
            releaseId: $this->registry->releaseId,
            schemaHash: $this->registry->checksum,
            expiresAt: $expiresAt,
            previewUrl: '/preview/'.$token,
            html: $previewHtml,
            headers: self::SECURITY_HEADERS,
            opaqueMarkers: $opaqueTokens,
            selectedLayerTrace: json_encode($layerTrace, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Single-use authorized redemption of the preview document HTML.
     * Re-verifies session, principal, site, expiry, one-time use, and live draft version.
     *
     * @return array{html: string, headers: array<string, string>}
     */
    public function redeemHtml(SiteScope $scope, Viewer $viewer, string $token, string $sessionId): array
    {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'preview');

        $record = $this->tickets->get($token);
        if ($record === null) {
            throw new ContentException('hidden', 404, 'Preview ticket not found.');
        }

        if (
            $record['installationId'] !== $scope->installationId
            || $record['siteId'] !== $scope->siteId
        ) {
            throw new ContentException('hidden', 404, 'Preview ticket belongs to another site.');
        }

        if (
            $record['sessionId'] !== $sessionId
            || $record['subjectId'] !== $principal->principalId()
            || $record['subjectVersion'] !== $principal->version
        ) {
            throw new ContentException('forbidden', 403, 'Preview ticket session or principal mismatch.');
        }

        if (
            $record['siteVersion'] !== $scope->version
            || $record['restoreEpoch'] !== $scope->physical->restoreEpoch
        ) {
            throw new ContentException('preview_stale', 409, 'Site scope changed since preview was issued.');
        }

        if ($this->tickets->now() >= $record['expiresAt']) {
            throw new ContentException('preview_expired', 403, 'Preview ticket has expired.');
        }

        if ($record['consumed'] === true) {
            throw new ContentException('preview_ticket_used', 403, 'Preview ticket has already been redeemed.');
        }

        $docKey = new DocumentKey($scope, (string) $record['nodeId'], (string) $record['locale']);
        $liveDraft = $this->rows->readDraft($scope, $docKey);
        if ($liveDraft === null || $liveDraft->version !== $record['draftVersion']) {
            throw new ContentException('preview_stale', 409, 'Draft version changed; issue a new preview.');
        }

        if ($record['releaseId'] !== $this->registry->releaseId || $record['schemaHash'] !== $this->registry->checksum) {
            throw new ContentException('preview_stale', 409, 'Schema or release changed; issue a new preview.');
        }

        $this->tickets->markConsumed($token);

        return [
            'html' => (string) $record['html'],
            'headers' => self::SECURITY_HEADERS,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, mixed> $lockedValues
     * @param array<string, mixed> $themeDefaults
     */
    private function buildBlockViewData(
        Placement $placement,
        array $sharedSections,
        array $lockedValues,
        array $themeDefaults,
        ?RecordSnapshot $pickupSnapshot,
    ): stdClass {
        $view = new stdClass();
        $spec = $this->registry->require($placement->type);

        $shared = [];
        if ($placement->preset !== null && isset($sharedSections[$placement->preset])) {
            $sec = $sharedSections[$placement->preset];
            $shared = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
        }

        if ($placement->type === 'core.text-media') {
            $view->heading = (string) ($placement->overrides['heading'] ?? '');
            $view->text = (string) ($placement->overrides['text'] ?? '');
            $view->image = null;
            if (is_array($placement->overrides['image'] ?? null)) {
                $img = new stdClass();
                $img->src = '/preview/media/'.rawurlencode((string) $placement->overrides['image']['fileRef']);
                $img->alt = (string) ($placement->overrides['image']['alt'] ?? '');
                $img->width = 960;
                $img->height = 640;
                $view->image = $img;
            }
            return $view;
        }

        if ($placement->type === 'studio.pickup-points') {
            $limitSpec = $spec->fields['limit'] ?? ['type' => 'integer', 'min' => 1, 'max' => 12, 'default' => 2];
            $resolvedLimit = $this->resolveField->handle(
                'limit',
                [
                    'locked' => $lockedValues,
                    'local' => $placement->overrides,
                    'shared' => $shared,
                    'call' => [],
                    'theme' => $themeDefaults,
                    'schema' => ['limit' => $limitSpec['default'] ?? 2],
                ],
                static fn (mixed $v): bool => FieldSchemaValidator::accepts($limitSpec, $v),
            );
            $limit = (int) ($resolvedLimit['value'] ?? 2);
            $lang = $spec->lang['ru'] ?? [];
            $view->label = (string) ($lang['label'] ?? 'Пункты выдачи');
            $view->emptyText = (string) ($lang['empty'] ?? 'Пока нет доступных пунктов.');
            $items = [];
            $rawItems = $pickupSnapshot !== null ? array_slice($pickupSnapshot->items, 0, $limit) : [];
            foreach ($rawItems as $row) {
                $item = new stdClass();
                $item->id = (string) ($row['id'] ?? '');
                $item->title = (string) ($row['title'] ?? '');
                $item->address = (string) ($row['address'] ?? '');
                if (isset($row['district']) && is_string($row['district'])) {
                    $item->district = $row['district'];
                }
                if (isset($row['message']) && is_string($row['message'])) {
                    $item->message = $row['message'];
                }
                $items[] = $item;
            }
            $view->items = $items;
            return $view;
        }

        foreach ($placement->overrides as $k => $v) {
            $view->{$k} = $v;
        }

        return $view;
    }

    /**
     * @param list<string> $instanceChain
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, mixed> $lockedValues
     * @param array<string, mixed> $themeDefaults
     * @param array<string, array<string, mixed>> $markers
     * @param list<string> $opaqueTokens
     * @return array{primary: string, fields: array<string, string>, items: array<string, string>}
     */
    private function registerPlacementMarkers(
        SiteScope $scope,
        DraftDocument $draft,
        string $slotName,
        array $instanceChain,
        Placement $placement,
        array $sharedSections,
        array $lockedValues,
        array $themeDefaults,
        ?RecordSnapshot $pickupSnapshot,
        array &$markers,
        array &$opaqueTokens,
    ): array {
        $spec = $this->registry->require($placement->type);
        $shared = [];
        if ($placement->preset !== null && isset($sharedSections[$placement->preset])) {
            $sec = $sharedSections[$placement->preset];
            $shared = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
        }

        $primaryField = $placement->type === 'studio.pickup-points' ? 'limit' : 'heading';
        $fieldTokens = [];
        $primaryToken = '';

        foreach ($spec->fields as $fieldId => $fieldSpec) {
            $resolved = $this->resolveField->handle(
                $fieldId,
                [
                    'locked' => $lockedValues,
                    'local' => $placement->overrides,
                    'shared' => $shared,
                    'call' => [],
                    'theme' => $themeDefaults,
                    'schema' => array_key_exists('default', $fieldSpec) ? [$fieldId => $fieldSpec['default']] : [],
                ],
                static fn (mixed $v): bool => FieldSchemaValidator::accepts($fieldSpec, $v),
            );
            $layer = $resolved['present'] ? $resolved['source'] : 'schema';
            $locked = $resolved['present'] && $resolved['locked'];

            $ref = 'm_'.bin2hex(random_bytes(12));
            $opaqueTokens[] = $ref;
            $fieldTokens[$fieldId] = $ref;
            if ($fieldId === $primaryField || $primaryToken === '') {
                $primaryToken = $ref;
            }

            $markers[$ref] = [
                'siteId' => $scope->siteId,
                'nodeId' => $draft->key->nodeId,
                'draftVersion' => $draft->version,
                'revision' => $draft->baseRevision !== null ? 'r'.$draft->baseRevision : 'd'.$draft->version,
                'instanceChain' => $instanceChain,
                'instance' => $placement->instance,
                'slot' => $slotName,
                'definition' => $placement->type,
                'fieldId' => $fieldId,
                'layer' => $layer,
                'locked' => $locked,
                'itemKey' => null,
                'sourceLink' => $placement->type === 'studio.pickup-points' ? 'studio.pickup-points' : null,
            ];
        }

        // For studio.pickup-points rows, register explicit itemKey -> limit field bindings (never direct address editing).
        $itemTokens = [];
        if ($placement->type === 'studio.pickup-points' && $pickupSnapshot !== null) {
            $limitLayer = $markers[$fieldTokens['limit']]['layer'] ?? 'schema';
            $limitLocked = $markers[$fieldTokens['limit']]['locked'] ?? false;
            foreach ($pickupSnapshot->items as $row) {
                $itemKey = (string) ($row['id'] ?? '');
                if ($itemKey === '') {
                    continue;
                }
                $itemRef = 'm_'.bin2hex(random_bytes(12));
                $opaqueTokens[] = $itemRef;
                $itemTokens[$itemKey] = $itemRef;
                $markers[$itemRef] = [
                    'siteId' => $scope->siteId,
                    'nodeId' => $draft->key->nodeId,
                    'draftVersion' => $draft->version,
                    'revision' => $draft->baseRevision !== null ? 'r'.$draft->baseRevision : 'd'.$draft->version,
                    'instanceChain' => $instanceChain,
                    'instance' => $placement->instance,
                    'slot' => $slotName,
                    'definition' => $placement->type,
                    'fieldId' => 'limit',
                    'layer' => $limitLayer,
                    'locked' => $limitLocked,
                    'itemKey' => $itemKey,
                    'sourceLink' => 'studio.pickup-points',
                ];
            }
        }

        return [
            'primary' => $primaryToken,
            'fields' => $fieldTokens,
            'items' => $itemTokens,
        ];
    }

    private function disableLiveActions(string $html): string
    {
        // Disable live forms and submit buttons in preview HTML without altering structure.
        $html = str_ireplace('<form', '<form data-preview-disabled="true" onsubmit="return false"', $html);
        return str_ireplace('<button', '<button disabled data-preview-disabled="true"', $html);
    }
}
