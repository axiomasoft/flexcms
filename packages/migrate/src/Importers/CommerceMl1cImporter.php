<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Importers;

use Closure;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Migrate\Contracts\CatalogProductSink;
use FlexCMS\Migrate\Data\ImportReport;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Exceptions\MigrateException;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use SimpleXMLElement;

/**
 * Resumable 1C CommerceML 2.x importer backed by `mig_jobs` and `mig_cursors`.
 *
 * Delegates catalog/pricing/inventory writes to {@see CatalogProductSink} so `flexcms/migrate`
 * remains commerce-agnostic in CMS-only editions. Enforces duplicate-SKU quarantine and rejects
 * fractional inventory quantities instead of silently rounding.
 */
final readonly class CommerceMl1cImporter
{
    public function __construct(
        private MigrationJobRepository $jobs,
        private ?CatalogProductSink $sink = null,
    ) {}

    /**
     * @param  ?Closure(string, string, int): void  $onStep  Optional callback (entityKind, externalId, processedCount)
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        string $commerceMlXml,
        string $channelId,
        string $priceListId,
        string $locationId,
        string $currencyCode,
        ?string $jobId = null,
        string $productTypeCode = 'cml_1c',
        ?Closure $onStep = null,
        ?CatalogProductSink $sink = null,
    ): ImportReport {
        $activeSink = $sink ?? $this->sink;
        if (! $activeSink instanceof CatalogProductSink) {
            throw new MigrateException('catalog_sink_unavailable', 422, 'No CatalogProductSink is registered; install flexstore/cms-bridge to import CommerceML catalogs.');
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($commerceMlXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }

        if (! $xml instanceof SimpleXMLElement) {
            throw new MigrateException('invalid_commerceml_xml', 422, 'Input is not valid 1C CommerceML XML.');
        }

        $resumed = $jobId !== null && $jobId !== '';
        $job = $this->jobs->requireOrStartJob($ctx, 'commerceml_1c', 'import', $actor->principalId(), $jobId, hash('sha256', $commerceMlXml));

        $counts = [
            'groups' => 0,
            'products' => 0,
            'offers' => 0,
            'prices' => 0,
            'stock' => 0,
            'quarantined' => 0,
        ];
        /** @var list<string> $warnings */
        $warnings = [];
        $skipped = 0;
        $processed = 0;
        $locale = $ctx->locale;

        try {
            $productTypeId = $activeSink->ensureProductType($productTypeCode, $locale, '1C CommerceML');

            // 1. Groups (categories)
            /** @var array<string, string> $groupIds */
            $groupIds = [];
            if (isset($xml->{'Классификатор'}->{'Группы'})) {
                $this->importGroups(
                    $activeSink,
                    $xml->{'Классификатор'}->{'Группы'},
                    null,
                    $job->id,
                    $locale,
                    $groupIds,
                    $counts,
                    $skipped,
                    $processed,
                    $onStep,
                );
            }

            // 2. Products
            /** @var array<string, array{productId: string, sku: string}> $productsByExternalId */
            $productsByExternalId = [];
            if (isset($xml->{'Каталог'}->{'Товары'}->{'Товар'})) {
                foreach ($xml->{'Каталог'}->{'Товары'}->{'Товар'} as $prodNode) {
                    $extId = trim((string) $prodNode->{'Ид'});
                    if ($extId === '') {
                        continue;
                    }
                    $sku = trim((string) $prodNode->{'Артикул'});
                    if ($sku === '') {
                        $sku = $this->sanitizeSku($extId);
                    }
                    $name = trim((string) $prodNode->{'Наименование'});
                    $desc = trim((string) $prodNode->{'Описание'});

                    $cursor = $this->jobs->findCursor($job->id, 'cml_product', $extId);
                    if ($cursor instanceof MigrationCursor) {
                        $productsByExternalId[$extId] = ['productId' => $cursor->localId, 'sku' => $sku];
                        $skipped++;

                        continue;
                    }

                    $handle = $this->sanitizeHandle($extId);
                    /** @var list<string> $catRefs */
                    $catRefs = [];
                    if (isset($prodNode->{'Группы'}->{'Ид'})) {
                        foreach ($prodNode->{'Группы'}->{'Ид'} as $gRef) {
                            $gKey = trim((string) $gRef);
                            if (isset($groupIds[$gKey])) {
                                $catRefs[] = $groupIds[$gKey];
                            }
                        }
                    }

                    $productId = $activeSink->createProduct(
                        productTypeId: $productTypeId,
                        handle: $handle,
                        locale: $locale,
                        name: $name !== '' ? $name : $handle,
                        description: $desc !== '' ? $desc : null,
                        categoryIds: $catRefs,
                        channelId: $channelId,
                    );
                    $productsByExternalId[$extId] = ['productId' => $productId, 'sku' => $sku];

                    $this->jobs->recordCursor($job->id, 'cml_product', $extId, $productId, hash('sha256', "{$extId}|{$sku}|{$name}"));
                    $counts['products']++;
                    $processed++;
                    if ($onStep instanceof Closure) {
                        $onStep('cml_product', $extId, $processed);
                    }
                }
            }

            // 3. Offers -> Variants, Prices, Inventory (with duplicate-SKU quarantine & strict integer stock)
            /** @var array<string, string> $seenOfferSkus sku => externalId */
            $seenOfferSkus = [];
            if (isset($xml->{'ПакетПредложений'}->{'Предложения'}->{'Предложение'})) {
                foreach ($xml->{'ПакетПредложений'}->{'Предложения'}->{'Предложение'} as $offerNode) {
                    $extId = trim((string) $offerNode->{'Ид'});
                    if ($extId === '') {
                        continue;
                    }
                    $productExtId = explode('#', $extId)[0];
                    $prodInfo = $productsByExternalId[$productExtId] ?? null;
                    if ($prodInfo === null) {
                        continue;
                    }

                    $offerSku = trim((string) $offerNode->{'Артикул'});
                    if ($offerSku === '') {
                        $offerSku = $prodInfo['sku'] !== '' ? $prodInfo['sku'] : $this->sanitizeSku($extId);
                    }
                    $normalizedSku = $this->sanitizeSku($offerSku);

                    if (isset($seenOfferSkus[$normalizedSku]) && $seenOfferSkus[$normalizedSku] !== $extId) {
                        $counts['quarantined']++;
                        $warnings[] = "duplicate_sku:{$normalizedSku}:{$extId}";

                        continue;
                    }
                    $seenOfferSkus[$normalizedSku] = $extId;

                    $offerCursor = $this->jobs->findCursor($job->id, 'cml_offer', $extId);
                    if ($offerCursor instanceof MigrationCursor) {
                        $parts = explode('|', $offerCursor->localId, 2);
                        $sellableRef = $parts[0];
                        $stockItemId = $parts[1] ?? '';
                        $skipped++;
                    } else {
                        $createdVariant = $activeSink->createVariantWithStockItem(
                            productId: $prodInfo['productId'],
                            sku: $normalizedSku,
                        );
                        $sellableRef = $createdVariant['sellableRef'];
                        $stockItemId = $createdVariant['stockItemId'];

                        $this->jobs->recordCursor(
                            $job->id,
                            'cml_offer',
                            $extId,
                            $sellableRef.'|'.$stockItemId,
                            hash('sha256', "{$extId}|{$normalizedSku}"),
                        );
                        $counts['offers']++;
                        $processed++;
                        if ($onStep instanceof Closure) {
                            $onStep('cml_offer', $extId, $processed);
                        }
                    }

                    // Price (idempotent via cml_price cursor)
                    $priceNode = $offerNode->{'Цены'}->{'Цена'}[0] ?? null;
                    if ($priceNode instanceof SimpleXMLElement) {
                        $priceStr = str_replace(',', '.', trim((string) $priceNode->{'ЦенаЗаЕдиницу'}));
                        $minor = (int) round(((float) $priceStr) * 100);
                        $priceHash = hash('sha256', "{$extId}|{$minor}|{$currencyCode}");
                        if ($minor >= 0 && ! $this->jobs->findCursor($job->id, 'cml_price', $extId) instanceof MigrationCursor) {
                            $activeSink->setPrice($priceListId, $sellableRef, $minor, $currencyCode);
                            $this->jobs->recordCursor($job->id, 'cml_price', $extId, (string) $minor, $priceHash);
                            $counts['prices']++;
                        }
                    }

                    // Stock: strictly integer units (quarantine fractional quantities instead of silent rounding)
                    $qtyRaw = trim((string) $offerNode->{'Количество'});
                    if ($qtyRaw !== '') {
                        $normalizedQty = str_replace(',', '.', $qtyRaw);
                        if (! is_numeric($normalizedQty)) {
                            $counts['quarantined']++;
                            $warnings[] = "invalid_quantity:{$extId}:{$qtyRaw}";

                            continue;
                        }
                        $qtyFloat = (float) $normalizedQty;
                        if (abs($qtyFloat - round($qtyFloat)) > 1e-9 || $qtyFloat < 0.0) {
                            $counts['quarantined']++;
                            $warnings[] = "fractional_quantity:{$extId}:{$qtyRaw}";

                            continue;
                        }
                        $qty = (int) round($qtyFloat);
                        if ($qty > 0 && ! $this->jobs->findCursor($job->id, 'cml_stock', $extId) instanceof MigrationCursor) {
                            $activeSink->receiveStock($stockItemId, $locationId, $qty);
                            $this->jobs->recordCursor($job->id, 'cml_stock', $extId, (string) $qty, hash('sha256', "{$extId}|{$qty}"));
                            $counts['stock']++;
                        }
                    }
                }
            }

            $this->jobs->markCompleted($job->id, $counts + ['skippedByCursor' => $skipped]);

            return new ImportReport(
                jobId: $job->id,
                sourceKind: 'commerceml_1c',
                resumed: $resumed,
                counts: $counts,
                skippedByCursor: $skipped,
                warnings: $warnings,
            );
        } catch (\Throwable $e) {
            $this->jobs->markFailed($job->id, $e instanceof MigrateException ? $e->errorCode : 'cml_import_interrupted', $counts + ['skippedByCursor' => $skipped]);
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $groupIds
     * @param  array<string, int>  $counts
     * @param  ?Closure(string, string, int): void  $onStep
     */
    private function importGroups(
        CatalogProductSink $sink,
        SimpleXMLElement $groupsNode,
        ?string $parentId,
        string $jobId,
        string $locale,
        array &$groupIds,
        array &$counts,
        int &$skipped,
        int &$processed,
        ?Closure $onStep,
    ): void {
        if (! isset($groupsNode->{'Группа'})) {
            return;
        }

        foreach ($groupsNode->{'Группа'} as $group) {
            $extId = trim((string) $group->{'Ид'});
            $name = trim((string) $group->{'Наименование'});
            if ($extId === '') {
                continue;
            }

            $cursor = $this->jobs->findCursor($jobId, 'cml_group', $extId);
            if ($cursor instanceof MigrationCursor) {
                $catId = $cursor->localId;
                $groupIds[$extId] = $cursor->localId;
                $skipped++;
            } else {
                $code = $this->sanitizeCode($extId);
                $catId = $sink->createCategory(
                    handle: $code,
                    locale: $locale,
                    name: $name !== '' ? $name : $code,
                    parentCategoryId: $parentId,
                );
                $groupIds[$extId] = $catId;
                $this->jobs->recordCursor($jobId, 'cml_group', $extId, $catId, hash('sha256', "{$extId}|{$name}"));
                $counts['groups']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('cml_group', $extId, $processed);
                }
            }

            if (isset($group->{'Группы'})) {
                $this->importGroups($sink, $group->{'Группы'}, $catId, $jobId, $locale, $groupIds, $counts, $skipped, $processed, $onStep);
            }
        }
    }

    private function sanitizeCode(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9_-]+/', '-', trim($raw)));
        $clean = trim($clean, '-_');
        if ($clean === '' || ! ctype_alnum($clean[0])) {
            $clean = 'grp-'.$clean;
        }

        return substr($clean, 0, 60);
    }

    private function sanitizeHandle(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9-]+/', '-', trim($raw)));
        $clean = trim($clean, '-');
        if ($clean === '' || ! ctype_alnum($clean[0])) {
            $clean = 'p-'.$clean;
        }

        return substr($clean, 0, 60);
    }

    private function sanitizeSku(string $raw): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($raw)));
        $clean = trim($clean, '-_');

        return $clean !== '' ? substr($clean, 0, 60) : 'SKU-1C';
    }
}
