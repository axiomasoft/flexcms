<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Importers;

use Closure;
use Commerz\Catalog\Categories\Data\AssignProductCategories;
use Commerz\Catalog\Categories\Data\CategoryId;
use Commerz\Catalog\Categories\Data\CreateCategory;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\ProductTypes\Exceptions\ProductTypeNotFound;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Stores\Data\ChannelId;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Migrate\Data\ImportReport;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Exceptions\MigrateException;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use SimpleXMLElement;

/**
 * Resumable 1C CommerceML 2.x importer backed by `mig_jobs` and `mig_cursors`.
 * Writes catalog, variants, prices, and stock strictly through public Commerz APIs.
 */
final readonly class CommerceMl1cImporter
{
    public function __construct(
        private MigrationJobRepository $jobs,
    ) {}

    /**
     * @param  ?Closure(string, string, int): void  $onStep  Optional callback (entityKind, externalId, processedCount)
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        string $commerceMlXml,
        ChannelId $channelId,
        PriceListId $priceListId,
        LocationId $locationId,
        Currency $currency,
        ?string $jobId = null,
        string $productTypeCode = 'cml_1c',
        ?Closure $onStep = null,
    ): ImportReport {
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
        ];
        $skipped = 0;
        $processed = 0;
        $locale = $ctx->locale;

        try {
            $commerceCtx = CommerceContext::for($channelId, $currency, $locale);
            try {
                $productType = Catalog::productTypes()->findByCode($productTypeCode);
            } catch (ProductTypeNotFound) {
                $productType = Catalog::productTypes()->create(new CreateProductType(
                    $productTypeCode,
                    LocalizedText::of($locale, '1C CommerceML'),
                ));
            }

            // 1. Groups (categories)
            /** @var array<string, string> $groupIds */
            $groupIds = [];
            if (isset($xml->{'Классификатор'}->{'Группы'})) {
                $this->importGroups(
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
                    $product = Catalog::products()->create(new CreateProduct(
                        $productType->id,
                        $handle,
                        LocalizedText::of($locale, $name !== '' ? $name : $handle),
                        $desc !== '' ? LocalizedText::of($locale, $desc) : null,
                    ));

                    $catRefs = [];
                    if (isset($prodNode->{'Группы'}->{'Ид'})) {
                        foreach ($prodNode->{'Группы'}->{'Ид'} as $gRef) {
                            $gKey = trim((string) $gRef);
                            if (isset($groupIds[$gKey])) {
                                $catRefs[] = new CategoryId($groupIds[$gKey]);
                            }
                        }
                    }
                    if ($catRefs !== []) {
                        Catalog::categories()->assign(new AssignProductCategories($product->id, $catRefs));
                    }

                    Catalog::listings()->publish(new PublishProduct($product->id, $channelId));
                    $productsByExternalId[$extId] = ['productId' => $product->id->value, 'sku' => $sku];

                    $this->jobs->recordCursor($job->id, 'cml_product', $extId, $product->id->value, hash('sha256', "{$extId}|{$sku}|{$name}"));
                    $counts['products']++;
                    $processed++;
                    if ($onStep instanceof Closure) {
                        $onStep('cml_product', $extId, $processed);
                    }
                }
            }

            // 3. Offers -> Variants, Prices, Inventory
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

                    $offerCursor = $this->jobs->findCursor($job->id, 'cml_offer', $extId);
                    if ($offerCursor instanceof MigrationCursor) {
                        $parts = explode('|', $offerCursor->localId, 2);
                        $sellable = SellableRef::fromString($parts[0]);
                        $itemId = new StockItemId($parts[1]);
                        $skipped++;
                    } else {
                        $variant = Catalog::variants()->create(new CreateVariant(
                            new ProductId($prodInfo['productId']),
                            $this->sanitizeSku($offerSku),
                        ));
                        $item = Inventory::items()->create(new CreateStockItem($variant->sku))->id;
                        Inventory::items()->link(new LinkSellable($variant->sellable, $item, 1));
                        $sellable = $variant->sellable;
                        $itemId = $item;

                        $this->jobs->recordCursor(
                            $job->id,
                            'cml_offer',
                            $extId,
                            $sellable.'|'.$itemId->value,
                            hash('sha256', "{$extId}|{$offerSku}"),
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
                        $priceHash = hash('sha256', "{$extId}|{$minor}|{$currency->code}");
                        if ($minor >= 0 && ! $this->jobs->findCursor($job->id, 'cml_price', $extId) instanceof MigrationCursor) {
                            Pricing::prices()->set(new SetPrice(
                                $priceListId,
                                $sellable,
                                Money::ofMinor($minor, $commerceCtx->currency),
                            ));
                            $this->jobs->recordCursor($job->id, 'cml_price', $extId, (string) $minor, $priceHash);
                            $counts['prices']++;
                        }
                    }

                    // Stock (strictly once via cml_stock cursor so resume never double-receives!)
                    $qtyRaw = trim((string) $offerNode->{'Количество'});
                    if ($qtyRaw !== '') {
                        $qty = (int) round((float) str_replace(',', '.', $qtyRaw));
                        if ($qty > 0 && ! $this->jobs->findCursor($job->id, 'cml_stock', $extId) instanceof MigrationCursor) {
                            Inventory::stock()->receive(new ReceiveStock($itemId, $locationId, $qty));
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
        SimpleXMLElement $groupsNode,
        ?CategoryId $parentId,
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
                $catId = new CategoryId($cursor->localId);
                $groupIds[$extId] = $cursor->localId;
                $skipped++;
            } else {
                $code = $this->sanitizeCode($extId);
                $created = Catalog::categories()->create(new CreateCategory(
                    $code,
                    LocalizedText::of($locale, $name !== '' ? $name : $code),
                    $parentId,
                ));
                $catId = $created->id;
                $groupIds[$extId] = $catId->value;
                $this->jobs->recordCursor($jobId, 'cml_group', $extId, $catId->value, hash('sha256', "{$extId}|{$name}"));
                $counts['groups']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('cml_group', $extId, $processed);
                }
            }

            if (isset($group->{'Группы'})) {
                $this->importGroups($group->{'Группы'}, $catId, $jobId, $locale, $groupIds, $counts, $skipped, $processed, $onStep);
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
