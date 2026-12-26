<?php

declare(strict_types=1);

namespace Tests\PreviousClient;

use Dom\HTMLDocument;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\CollectPageReferences;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use stdClass;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\ConfirmedSnapshot;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Studio\Pickup\Queries\RecordSnapshot;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\PreviousClient\Clients\NMinusOne;
use UnexpectedValueException;

require_once dirname(__DIR__).'/Feature/Publication/PublicationTestCase.php';
require_once __DIR__.'/Clients/NMinusOne.php';

/**
 * T13 Previous-Client & HTTP v1 Compatibility Suite (C2/C4/C5/C6/J5/N10):
 * - Golden vector compatibility & negative schema/semantic mutations via independent NMinusOne.
 * - CollectPageReferences single-batch deduplication (1, 12, 24 items), source isolation & conflict control.
 * - Three-channel parity (ResolvePage PHP DTO, Blade HTML DOM, GET /api/v1/page JSON, T12 ListPickupPoints).
 * - Warm cache + live FieldPolicy/RestrictionJournal revocation (zero 304, zero canary leaks).
 * - Optional unavailable block vs required 503, HTTP security boundary order, stale publish 409, and rollback.
 */
final class PreviousClientTest extends PublicationTestCase
{
    private const string CANARY = '__CN_CLOSED__';

    private function blockFixture(string $relative): mixed
    {
        $file = $this->repoRoot.'/plan/examples/blocks/fixtures/'.$relative.'.json';
        $raw = (string) file_get_contents($file);

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testGoldenVectorsAndNegativeSchemaMutations(): void
    {
        $reader = new NMinusOne();
        $expectedPickup = $this->blockFixture('expected/reader-n-minus-one');

        // 1. UnknownCompact & additive fields: g41, g43, g44-after-district, older-client-input
        foreach (['page-g41', 'page-g43', 'page-g44-after-district', 'older-client-input'] as $fixture) {
            $page = $this->blockFixture('expected/'.$fixture);
            self::assertSame($expectedPickup, $reader->read($page), "N-1 projection mismatch for {$fixture}");
        }

        // 2. MissingAction: unknown required block needs safe canonical href '/delivery'
        $older = $this->blockFixture('expected/older-client-input');
        $withLink = $expectedPickup;
        $withLink[] = ['kind' => 'link', 'href' => '/delivery'];
        self::assertSame($withLink, $reader->read($older, ['promo-3']));

        $badFallback = $older;
        $badFallback['blocks'][2]['fallback']['href'] = '/outside';
        try {
            $reader->read($badFallback, ['promo-3']);
            self::fail('Expected missing_action_fallback for /outside');
        } catch (UnexpectedValueException $e) {
            self::assertSame('missing_action_fallback', $e->getMessage());
        }

        // 3. OptionalUnavailable: raw json_decode preserves stdClass {} for empty entities
        $optRaw = (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/expected/optional-unavailable.json');
        $optObj = json_decode($optRaw, false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $optObj->entities);
        self::assertSame([], get_object_vars($optObj->entities));
        self::assertSame('unavailable', $optObj->blocks[1]->status);
        self::assertSame([], $optObj->blocks[1]->data->refs);

        // 4. Store offer v1 invariants (string minor, currency, bool available, semantic flip)
        $store = $this->blockFixture('expected/store-g43');
        $expectedStore = $this->blockFixture('expected/reader-store-n-minus-one');
        self::assertSame($expectedStore, $reader->read($store));

        $intMinor = $store;
        $intMinor['entities']['offer:v1']['price']['minor'] = 129900;
        try {
            $reader->read($intMinor);
            self::fail('Expected invalid_offer for integer minor');
        } catch (UnexpectedValueException $e) {
            self::assertSame('invalid_offer', $e->getMessage());
        }

        $noCurrency = $store;
        unset($noCurrency['entities']['offer:v1']['price']['currency']);
        try {
            $reader->read($noCurrency);
            self::fail('Expected invalid_offer for missing currency');
        } catch (UnexpectedValueException $e) {
            self::assertSame('invalid_offer', $e->getMessage());
        }

        $strAvail = $store;
        $strAvail['entities']['offer:v1']['available'] = 'false';
        try {
            $reader->read($strAvail);
            self::fail('Expected invalid_offer for string available');
        } catch (UnexpectedValueException $e) {
            self::assertSame('invalid_offer', $e->getMessage());
        }

        $flippedAvail = $store;
        $flippedAvail['entities']['offer:v1']['available'] = false;
        self::assertNotSame($expectedStore, $reader->read($flippedAvail));

        // 5. Unresolved reference fails closed
        $dangling = $this->blockFixture('expected/page-g43');
        $dangling['blocks'][1]['data']['refs'][0] = 'point:deleted';
        try {
            $reader->read($dangling);
            self::fail('Expected unresolved_reference');
        } catch (UnexpectedValueException $e) {
            self::assertSame('unresolved_reference', $e->getMessage());
        }

        // 6. Pure CMS boundary: packages/publication never imports Storefront or Commerz; /api/v1/offers absent
        $pubFiles = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->repoRoot.'/packages/publication/src'),
        );
        foreach ($pubFiles as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $src = (string) file_get_contents($file->getPathname());
                self::assertDoesNotMatchRegularExpression('/^\s*use\s+[^\n]*(Storefront|Commerz|ListOffers)/mi', $src, $file->getPathname());
                self::assertDoesNotMatchRegularExpression('/\b(FlexStore|Commerz)\\\\/', $src, $file->getPathname());
            }
        }
        $routes = array_map(static fn ($r): string => $r->uri(), app('router')->getRoutes()->getRoutes());
        self::assertContains('api/v1/page', $routes);
        self::assertSame($this->profile === 'store', in_array('api/v1/offers', $routes, true));
        $this->assertCleanScopeTickets();
    }

    public function testCollectPageReferencesGroupsAndConflictControl(): void
    {
        $readPlan = $this->blockFixture('cases/read-plan');
        $collector = new CollectPageReferences();

        $placements = [];
        foreach ($readPlan['placements'] as $p) {
            $placements[] = [
                'instance' => $p['instance'],
                'type' => 'studio.pickup-points',
                'source' => 'studio.pickup-points:'.$readPlan['source'],
                'sourceVersion' => $readPlan['sourceVersion'],
                'entityPrefix' => 'point',
                'collection' => $readPlan['source'],
                'limit' => $p['limit'],
                'requestedIds' => $p['requests'],
                'visible' => $p['visible'] ?? true,
                'policyVersion' => $readPlan['policyVersion'],
                'allowedFields' => $readPlan['fields'],
                'requiredFields' => ['id', 'title', 'address'],
            ];
        }

        $planned = $collector->plan($this->siteA, Viewer::guest(), 43, $placements);
        self::assertSame($readPlan['expected']['groupCount'], $planned['groupCount']);
        $onlyGroup = array_values($planned['groups'])[0];
        self::assertSame($readPlan['expected']['requestedIds'], $onlyGroup['requestedIds']);
        self::assertArrayNotHasKey('private-1', array_column($onlyGroup['placements'], null, 'instance'));

        $manifest = \FlexCMS\Publication\Data\Manifest::create(
            installationId: $this->siteA->installationId,
            siteId: $this->siteA->siteId,
            locale: $this->siteA->locale,
            generation: 43,
            baseGeneration: 42,
            release: 'b1',
            theme: 'agency',
            nodes: [],
            routes: [],
        );

        $calls = 0;
        $collected = $collector->collect(
            $this->siteA,
            Viewer::guest(),
            $manifest,
            $placements,
            static function () use (&$calls, $readPlan): array {
                ++$calls;
                $rows = [];
                foreach ($readPlan['responseOrder'] as $id) {
                    $rows[] = [
                        'id' => $id,
                        'title' => "Title {$id}",
                        'address' => "Addr {$id}",
                        'internal' => self::CANARY,
                    ];
                }

                return $rows;
            },
        );

        self::assertSame(1, $calls);
        self::assertSame(1, $collected['groupCount']);
        self::assertSame($readPlan['expected']['entities'], array_keys($collected['entities']));
        foreach ($readPlan['expected']['placements'] as $inst => $expectedRefs) {
            self::assertSame($expectedRefs, $collected['placements'][$inst]['refs']);
        }
        self::assertStringNotContainsString(self::CANARY, json_encode($collected, JSON_THROW_ON_ERROR));

        // Different sources with matching local ID 'info1' MUST NOT merge read groups
        $twoSources = [
            [
                'instance' => 'a-1',
                'type' => 'studio.pickup-points',
                'source' => 'studio.pickup-points:city',
                'sourceVersion' => 'v1',
                'entityPrefix' => 'point',
                'collection' => 'city',
                'limit' => 2,
                'requestedIds' => ['info1'],
                'allowedFields' => ['id', 'title', 'address'],
                'requiredFields' => ['id', 'title', 'address'],
            ],
            [
                'instance' => 'b-1',
                'type' => 'studio.pickup-points',
                'source' => 'other.source:branch',
                'sourceVersion' => 'v1',
                'entityPrefix' => 'branch',
                'collection' => 'branch',
                'limit' => 2,
                'requestedIds' => ['info1'],
                'allowedFields' => ['id', 'title', 'address'],
                'requiredFields' => ['id', 'title', 'address'],
            ],
        ];
        $twoPlan = $collector->plan($this->siteA, Viewer::guest(), 43, $twoSources);
        self::assertSame(2, $twoPlan['groupCount']);

        // X: Conflict control — same key with conflicting facts rejects optional placement (no silent overwrite)
        $conflicting = [
            [
                'instance' => 'p-1',
                'type' => 'studio.pickup-points',
                'source' => 'studio.pickup-points:city',
                'sourceVersion' => 'v1',
                'entityPrefix' => 'point',
                'collection' => 'city',
                'limit' => 1,
                'requestedIds' => ['info1'],
                'policyVersion' => 'v1',
                'allowedFields' => ['id', 'title', 'address'],
                'requiredFields' => ['id', 'title', 'address'],
            ],
            [
                'instance' => 'p-2',
                'type' => 'studio.pickup-points',
                'source' => 'studio.pickup-points:city',
                'sourceVersion' => 'v2',
                'entityPrefix' => 'point',
                'collection' => 'city',
                'limit' => 1,
                'requestedIds' => ['info1'],
                'policyVersion' => 'v2',
                'allowedFields' => ['id', 'title', 'address', 'district'],
                'requiredFields' => ['id', 'title', 'address'],
            ],
        ];
        $conflictResult = $collector->collect(
            $this->siteA,
            Viewer::guest(),
            $manifest,
            $conflicting,
            static function (array $group): array {
                if ($group['sourceVersion'] === 'v1') {
                    return [['id' => 'info1', 'title' => 'First', 'address' => 'Addr 1']];
                }

                return [['id' => 'info1', 'title' => 'Tampered', 'address' => 'Addr 1', 'district' => 'North']];
            },
        );
        self::assertSame('ok', $conflictResult['placements']['p-1']['status']);
        self::assertSame('unavailable', $conflictResult['placements']['p-2']['status']);
        self::assertSame('First', $conflictResult['entities']['point:info1']['title']);
        self::assertArrayNotHasKey('district', $conflictResult['entities']['point:info1']);

        // Narrower vs wider optional fields with identical core facts -> safe intersection (district omitted)
        $intersectResult = $collector->collect(
            $this->siteA,
            Viewer::guest(),
            $manifest,
            $conflicting,
            static function (array $group): array {
                if ($group['sourceVersion'] === 'v1') {
                    return [['id' => 'info1', 'title' => 'Same', 'address' => 'Addr 1']];
                }

                return [['id' => 'info1', 'title' => 'Same', 'address' => 'Addr 1', 'district' => 'North']];
            },
        );
        self::assertSame('ok', $intersectResult['placements']['p-2']['status']);
        self::assertArrayNotHasKey('district', $intersectResult['entities']['point:info1']);
        $this->assertCleanScopeTickets();
    }

    public function testScale1_12_24AndThreeChannelParityWithZeroNPlusOneSql(): void
    {
        $this->seedPickupPoints(24);
        $snap1 = $this->prepareCitySnapshot(1, 'r1');
        $snap12 = $this->prepareCitySnapshot(12, 'r12');
        $snap24 = $this->prepareCitySnapshot(24, 'r24');

        $rows = new DocumentRows();
        $rows->createNode($this->siteA, 'delivery', NodeKind::Page);
        $rows->createNode($this->siteA, 'main-menu', NodeKind::Menu);
        $menuRev = $this->sealDocument('main-menu', NodeKind::Menu, new MenuBody([new \FlexCMS\Content\Documents\InternalLink('Выдача', 'delivery')]));

        // Generation 1: 1 pickup point
        $rev1 = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'default', null, ['collection' => 'city', 'limit' => 1]),
                ]),
            ],
        ));
        $g1 = $this->publishGeneration(null, ['delivery' => ['ru' => $rev1->revision], 'main-menu' => ['ru' => $menuRev->revision]], ['city' => $snap1->toArray()], 't13-g1');

        // Generation 2: 12 pickup points (compact variant!)
        $rev2 = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 12]),
                ]),
            ],
        ));
        $g2 = $this->publishGeneration($g1->generation, ['delivery' => ['ru' => $rev2->revision]], ['city' => $snap12->toArray()], 't13-g2');

        // Generation 3: 24 pickup points split across 2 placements of 12 + 3rd placement with repeated refs
        $rev3 = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 12]),
                    new Placement('front-8', 'studio.pickup-points', 1, 'default', null, ['collection' => 'city', 'limit' => 12, 'afterId' => 'info12']),
                    new Placement('side-1', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 4]),
                ]),
            ],
        ));
        $g3 = $this->publishGeneration($g2->generation, ['delivery' => ['ru' => $rev3->revision]], ['city' => $snap24->toArray()], 't13-g3');

        // Measure 24-item generation across HTTP JSON v1, PHP ResolvePage, Blade HTML, and T12 local ListPickupPoints
        Http::preventStrayRequests();
        $httpCount = 0;
        Http::fake(static function () use (&$httpCount) {
            ++$httpCount;
            throw new \RuntimeException('Unexpected internal HTTP call during page read.');
        });

        $sqlCounts = [];
        $activeLog = null;
        DB::listen(static function (QueryExecuted $q) use (&$activeLog): void {
            if ($activeLog !== null) {
                $activeLog[] = $q->sql;
            }
        });

        // Baseline SQL count on g1 (1 card) and g2 (12 cards) would match; verify on g3 (24 cards) after publishing g1->g2->g3,
        // and verify SQL count on g1 by reading g1 right after publishing g1 above. Let's measure g3 vs a fresh 1-card g4 rollback!
        $activeLog = [];
        $phpView = $this->asGuestA(fn () => app(ResolvePage::class)->handle($this->siteA, Viewer::guest(), new PageRequest('/delivery', 'a.test')));
        $phpSql = $activeLog;
        $activeLog = null;
        self::assertSame(200, $phpView->status);
        self::assertCount(24, $phpView->entities);
        self::assertSame(0, $httpCount);

        $cstSql = array_values(array_filter($phpSql, static fn (string $s): bool => str_contains($s, 'cst_')));
        self::assertSame([], $cstSql, 'Guest read of published generation must execute 0 SQL on working cst_* tables');
        $sqlCounts['24_php'] = count($phpSql);

        // HTTP GET /api/v1/page?path=%2Fdelivery
        $activeLog = [];
        $apiResp = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        $apiSql = $activeLog;
        $activeLog = null;
        self::assertSame(200, $apiResp->getStatusCode());
        self::assertTrue($apiResp->headers->hasCacheControlDirective('private'));
        self::assertTrue($apiResp->headers->hasCacheControlDirective('no-store'));
        self::assertSame(0, $httpCount);
        $cstApiSql = array_values(array_filter($apiSql, static fn (string $s): bool => str_contains($s, 'cst_')));
        self::assertSame([], $cstApiSql, 'API read must execute 0 SQL on working cst_* tables');
        $sqlCounts['24_api'] = count($apiSql);

        $rawApiJson = (string) $apiResp->getContent();
        $apiObj = json_decode($rawApiJson, false, flags: JSON_THROW_ON_ERROR);
        $apiArr = json_decode($rawApiJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $apiObj->entities);
        self::assertSame('g'.$g3->generation, $apiArr['generation']);
        self::assertSame('https://a.test/delivery', $apiArr['canonical']);
        self::assertCount(4, $apiArr['blocks']);
        self::assertCount(12, $apiArr['blocks'][1]['data']['refs']);
        self::assertCount(12, $apiArr['blocks'][2]['data']['refs']);
        self::assertCount(4, $apiArr['blocks'][3]['data']['refs']);
        self::assertCount(24, $apiArr['entities']);
        self::assertSame('point:info01', $apiArr['blocks'][1]['data']['refs'][0]);
        self::assertSame('point:info13', $apiArr['blocks'][2]['data']['refs'][0]);
        self::assertSame('point:info01', $apiArr['blocks'][3]['data']['refs'][0]);

        // Blade HTML GET /delivery
        $htmlResp = $this->dispatchPublicRequest('/delivery', 'a.test');
        self::assertSame(200, $htmlResp->getStatusCode());
        self::assertTrue($htmlResp->headers->hasCacheControlDirective('private'));
        self::assertTrue($htmlResp->headers->hasCacheControlDirective('no-store'));
        $doc = HTMLDocument::createFromString((string) $htmlResp->getContent(), LIBXML_NOERROR, 'UTF-8');
        $rowsInDom = $doc->querySelectorAll('.pickup__row');
        self::assertSame(28, $rowsInDom->length);

        // N-1 independent client reads all 28 cards cleanly (12 + 12 + 4 + 1 text-media = 29 cards)
        $nMinusOneCards = (new NMinusOne())->read($apiArr);
        self::assertCount(29, $nMinusOneCards);
        self::assertSame(['kind' => 'text', 'heading' => 'Как получить заказ', 'text' => 'Вход со двора.'], $nMinusOneCards[0]);
        self::assertSame(['kind' => 'point', 'title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1'], $nMinusOneCards[1]);
        self::assertSame(['kind' => 'point', 'title' => 'Пункт выдачи #13', 'address' => 'Улица Тестовая, 13'], $nMinusOneCards[13]);

        // T12 local ListPickupPoints parity on the exact same confirmed snapshot
        $manifest = app(\FlexCMS\Publication\Internal\GenerationRows::class)->load($this->siteA, new \FlexCMS\Publication\Data\GenerationRef($this->siteA->installationId, $this->siteA->siteId, $g3->generation));
        self::assertNotNull($manifest);
        $normSnap = SnapshotNormalizer::verifyAndNormalize($this->siteA, $manifest->snapshots['city'], 'city');
        $colKey = new \Studio\Pickup\Queries\CollectionKey(
            cityId: $normSnap['collectionKey']['cityId'],
            limit: $normSnap['collectionKey']['limit'],
            afterId: $normSnap['collectionKey']['afterId'],
            schemaVersion: $normSnap['collectionKey']['schemaVersion'],
        );
        $confirmed = new ConfirmedSnapshot(
            revision: $normSnap['revision'],
            generation: 'g'.$manifest->generation,
            confirmedBy: 'flexcms/publication',
            installationId: $this->siteA->installationId,
            siteId: $this->siteA->siteId,
            locale: $this->siteA->locale,
            schemaVersion: $normSnap['schemaVersion'],
            collectionKey: $colKey,
            city: $normSnap['city'],
            items: $normSnap['items'],
            sourceDigest: $normSnap['sourceDigest'],
        );
        $localList = $this->asGuestA(fn () => app(ListPickupPoints::class)->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', limit: 24, snapshot: $confirmed),
        ));
        self::assertCount(24, $localList->items);
        self::assertSame($localList->items[0]['title'], $apiArr['entities']['point:info01']['title']);
        self::assertSame($localList->items[0]['address'], $apiArr['entities']['point:info01']['address']);
        self::assertSame($localList->items[0]['district'], $apiArr['entities']['point:info01']['district']);

        // Also publish g4 with 1 item and verify SQL count does NOT grow between 1 and 24 items (0 N+1 per card)
        $this->publishGeneration($g3->generation, ['delivery' => ['ru' => $rev1->revision]], ['city' => $snap1->toArray()], 't13-g4-1item');
        $activeLog = [];
        $api1Resp = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        $api1Sql = $activeLog;
        $activeLog = null;
        self::assertSame(200, $api1Resp->getStatusCode());
        $api1Arr = json_decode((string) $api1Resp->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $api1Arr['entities']);
        self::assertSame(count($api1Sql), $sqlCounts['24_api'], 'SQL count must be identical for 1 vs 24 cards (zero N+1)');
        $this->assertCleanScopeTickets();
    }

    public function testClosedAfterWarmCanariesErrorsStalePublishAndRollback(): void
    {
        $this->seedPickupPoints(4);
        $snapV1 = $this->prepareCitySnapshot(4, 'r7', schemaVersion: 1);
        $snapV2 = $this->prepareCitySnapshot(4, 'r9', schemaVersion: 2);

        $rows = new DocumentRows();
        $rows->createNode($this->siteA, 'delivery', NodeKind::Page);
        $rows->createNode($this->siteA, 'main-menu', NodeKind::Menu);
        $menuRev = $this->sealDocument('main-menu', NodeKind::Menu, new MenuBody([new \FlexCMS\Content\Documents\InternalLink('Выдача', 'delivery')]));

        $gd = $this->prepareRealGdGrant('upload-t13', 'use-t13-intro', self::CONSUMER_DELIVERY, 'intro-2', 'image');

        // g1: default variant, v1 snapshot (no district), real GD grant
        $rev1 = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Как получить заказ',
                        'text' => 'Вход со двора.',
                        'image' => ['fileRef' => $gd['source']->fileId, 'alt' => 'Вывеска', 'decorative' => false],
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'default', null, ['collection' => 'city', 'limit' => 2]),
                ]),
            ],
        ));
        $g1 = $this->publishGeneration(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $rev1->revision], 'main-menu' => ['ru' => $menuRev->revision]],
            snapshots: ['city' => $snapV1->toArray()],
            opKey: 't13-c-g1',
            grants: [$gd['grant']],
        );

        // g2: compact variant, v2 snapshot (with district)
        $rev2 = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Как получить заказ',
                        'text' => 'Вход со двора.',
                        'image' => ['fileRef' => $gd['source']->fileId, 'alt' => 'Вывеска', 'decorative' => false],
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 2]),
                ]),
            ],
        ));
        $g2 = $this->publishGeneration(
            baseGeneration: $g1->generation,
            revisions: ['delivery' => ['ru' => $rev2->revision]],
            snapshots: ['city' => $snapV2->toArray()],
            opKey: 't13-c-g2',
            grants: [$gd['grant']],
        );

        // Warm cache on g2 — district and image are initially visible
        $warmJson = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        self::assertSame(200, $warmJson->getStatusCode());
        $warmData = json_decode((string) $warmJson->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Северный', $warmData['entities']['point:info01']['district']);
        self::assertArrayHasKey('image', $warmData['blocks'][0]['data']);
        self::assertArrayNotHasKey('fileRef', $warmData['blocks'][0]['data']['image']);

        $warmHtml = $this->dispatchPublicRequest('/delivery', 'a.test');
        self::assertSame(200, $warmHtml->getStatusCode());
        self::assertStringContainsString('Северный', (string) $warmHtml->getContent());

        // ClosedAfterWarm: close 'district' via live FieldPolicy AND revoke media via RestrictionJournal
        $this->app->instance(FieldPolicy::class, new class implements FieldPolicy {
            public function closedFields(SiteScope $scope, Viewer $viewer, string $blockType): array
            {
                return $blockType === 'studio.pickup-points' ? ['district'] : [];
            }

            public function policyVersion(SiteScope $scope, Viewer $viewer): string
            {
                return 'v2-closed-district';
            }
        });
        $this->journal->intent($this->siteA, 't13-revoke-photo', 'use-t13-intro');

        // Send conditional headers (If-None-Match / If-Modified-Since) — MUST NOT return 304!
        $closedApi = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test', [
            'HTTP_IF_NONE_MATCH' => '"g2"',
            'HTTP_IF_MODIFIED_SINCE' => 'Wed, 21 Oct 2015 07:28:00 GMT',
        ]);
        self::assertSame(200, $closedApi->getStatusCode());
        self::assertTrue($closedApi->headers->hasCacheControlDirective('private'));
        self::assertTrue($closedApi->headers->hasCacheControlDirective('no-store'));
        $closedBody = (string) $closedApi->getContent();
        $closedArr = json_decode($closedBody, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('district', $closedArr['entities']['point:info01']);
        self::assertArrayNotHasKey('image', $closedArr['blocks'][0]['data']);
        self::assertStringNotContainsString('Северный', $closedBody);

        $closedHtml = $this->dispatchPublicRequest('/delivery', 'a.test', [
            'HTTP_IF_NONE_MATCH' => '"g2"',
        ]);
        self::assertSame(200, $closedHtml->getStatusCode());
        self::assertStringNotContainsString('Северный', (string) $closedHtml->getContent());
        self::assertStringNotContainsString('/media/', (string) $closedHtml->getContent());
        $this->assertCleanCanary($closedBody);
        $this->assertCleanCanary((string) $closedHtml->getContent());

        // Restore FieldPolicy + Journal and verify ExtensionGate optional unavailable -> status=unavailable + entities={}
        $this->app->offsetUnset(FieldPolicy::class);
        $this->app->instance(ExtensionGate::class, new class implements ExtensionGate {
            public function forRender(SiteScope $scope, string $package, int $grantVersion): array
            {
                return ['allowed' => false, 'reason' => 'disabled', 'grantVersion' => $grantVersion, 'fallback' => true];
            }
        });
        $rev3Ext = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 2]),
                ]),
            ],
        ));
        $g3 = $this->publishGeneration(
            baseGeneration: $g2->generation,
            revisions: ['delivery' => ['ru' => $rev3Ext->revision]],
            snapshots: ['city' => $snapV2->toArray()],
            opKey: 't13-c-g3',
            activeExtensions: [['package' => 'studio/pickup', 'blockType' => 'studio.pickup-points', 'grantVersion' => 1]],
        );

        $unavailResp = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        self::assertSame(200, $unavailResp->getStatusCode());
        $unavailObj = json_decode((string) $unavailResp->getContent(), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $unavailObj->entities);
        self::assertSame([], get_object_vars($unavailObj->entities));
        self::assertSame('unavailable', $unavailObj->blocks[1]->status);
        self::assertSame([], $unavailObj->blocks[1]->data->refs);
        self::assertSame('/delivery', $unavailObj->blocks[1]->fallback->href);

        // Required block failure -> 503 retry_later with zero partial facts
        $rev4Req = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city', 'limit' => 2], [], ['required' => true]),
                ]),
            ],
        ));
        $g4 = $this->publishGeneration(
            baseGeneration: $g3->generation,
            revisions: ['delivery' => ['ru' => $rev4Req->revision]],
            snapshots: ['city' => $snapV2->toArray()],
            opKey: 't13-c-g4',
            activeExtensions: [['package' => 'studio/pickup', 'blockType' => 'studio.pickup-points', 'grantVersion' => 1]],
        );
        $err503 = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        self::assertSame(503, $err503->getStatusCode());
        self::assertSame('application/problem+json', $err503->headers->get('Content-Type'));
        self::assertSame('5', $err503->headers->get('Retry-After'));
        $err503Body = json_decode((string) $err503->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('retry_later', $err503Body['code']);
        self::assertStringNotContainsString('Как получить заказ', (string) $err503->getContent());

        // Clear ExtensionGate override
        $this->app->offsetUnset(ExtensionGate::class);

        // HTTP security boundary checks on /api/v1/page
        $unknownHost = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'unknown.test');
        self::assertSame(404, $unknownHost->getStatusCode());
        self::assertSame('not_found', json_decode((string) $unknownHost->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);

        foreach ([
            '/api/v1/page?path=%2Fdelivery&siteId='.$this->siteB->siteId,
            '/api/v1/page?path=%2Fdelivery&draft=1',
            '/api/v1/page?path=%2Fdelivery&revision=r1',
            '/api/v1/page?path=%2Fdelivery&internal=true',
            '/api/v1/page?path=%2Fdelivery&path=%2Fpromo',
            '/api/v1/page?path=%252Fdelivery',
            '/api/v1/page?path=%2F..%2Fadmin',
        ] as $badUrl) {
            $badResp = $this->dispatchPublicRequest($badUrl, 'a.test');
            self::assertSame(422, $badResp->getStatusCode(), "Expected 422 for {$badUrl}");
            self::assertSame('application/problem+json', $badResp->headers->get('Content-Type'));
            self::assertSame('invalid_input', json_decode((string) $badResp->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        }

        $notFound = $this->dispatchPublicRequest('/api/v1/page?path=%2Fmissing-page', 'a.test');
        self::assertSame(404, $notFound->getStatusCode());
        self::assertSame('not_found', json_decode((string) $notFound->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);

        // StalePublish: trying to prepare from stale baseGeneration=1 when head is g4 -> 409 conflict
        try {
            $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(baseGeneration: 1, revisions: ['delivery' => [$this->siteA->locale => $rev1->revision]], snapshots: ['city' => $snapV1->toArray()]),
            ));
            self::fail('Expected 409 stale_base_generation');
        } catch (PublicationException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertSame('stale_base_generation', $e->errorCode);
        }
        $this->sessionAs($this->publisherA);
        $httpStalePrep = $this->postJson('https://a.test/admin/publication/prepare', [
            'baseGeneration' => 1,
            'revisions' => ['delivery' => ['ru' => $rev1->revision]],
            'snapshots' => ['city' => $snapV1->toArray()],
        ]);
        $httpStalePrep->assertStatus(409);
        self::assertSame('stale_base_generation', $httpStalePrep->json('code'));
        $httpStalePub = $this->postJson('https://a.test/admin/publication/publish', [
            'operationKey' => 'http-stale-pub',
            'baseGeneration' => 1,
            'revisions' => ['delivery' => ['ru' => $rev1->revision]],
            'impactRef' => str_repeat('a', 64),
            'manifestRef' => str_repeat('b', 64),
        ]);
        $httpStalePub->assertStatus(409);
        $headAfterStale = DB::table('pub_heads')->where('site_id', $this->siteA->siteId)->value('generation');
        self::assertSame($g4->generation, (int) $headAfterStale);

        // Cross-site isolation: siteA -> siteB error -> siteA in same process
        $okA1 = $this->asGuestA(fn () => app(ResolvePage::class)->handle($this->siteA, Viewer::guest(), new PageRequest('/delivery', 'a.test')));
        self::assertSame(200, $okA1->status);
        $errB = $this->asGuestB(fn () => app(ResolvePage::class)->handle($this->siteB, Viewer::guest(), new PageRequest('/delivery', 'b.test')));
        self::assertSame(404, $errB->status);
        $okA2 = $this->asGuestA(fn () => app(ResolvePage::class)->handle($this->siteA, Viewer::guest(), new PageRequest('/delivery', 'a.test')));
        self::assertSame(200, $okA2->status);
        self::assertSame($okA1->manifestHash, $okA2->manifestHash);

        // Rollback (B): restore r1 (default, no district, no image revocation) in new generation g5
        $rev5Rollback = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
            parentId: null,
            slug: 'delivery',
            seo: ['title' => 'Выдача', 'index' => true],
            slots: [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Как получить заказ', 'text' => 'Вход со двора.']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'default', null, ['collection' => 'city', 'limit' => 2]),
                ]),
            ],
        ));
        $g5 = $this->publishGeneration(
            baseGeneration: $g4->generation,
            revisions: ['delivery' => ['ru' => $rev5Rollback->revision]],
            snapshots: ['city' => $snapV1->toArray()],
            opKey: 't13-c-g5-rollback',
        );
        $rbApi = $this->dispatchPublicRequest('/api/v1/page?path=%2Fdelivery', 'a.test');
        self::assertSame(200, $rbApi->getStatusCode());
        $rbArr = json_decode((string) $rbApi->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('g'.$g5->generation, $rbArr['generation']);
        self::assertSame('default', $rbArr['blocks'][1]['variant']);
        self::assertArrayNotHasKey('district', $rbArr['entities']['point:info01']);
        $rbCards = (new NMinusOne())->read($rbArr);
        self::assertCount(3, $rbCards);
        $this->assertCleanScopeTickets();
    }

    private function seedPickupPoints(int $count): void
    {
        DB::table('cst_cities')->insert([
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'id' => 'c1',
            'locale' => 'ru',
            'title' => 'Москва',
            'version' => 1,
        ]);

        for ($i = 1; $i <= $count; ++$i) {
            $id = sprintf('info%02d', $i);
            DB::table('cst_pickup_points')->insert([
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'id' => $id,
                'locale' => 'ru',
                'version' => 1,
                'title' => $i === 1 ? 'Пункт на площади' : "Пункт выдачи #{$i}",
                'address' => $i === 1 ? 'Тестовая площадь, 1' : "Улица Тестовая, {$i}",
                'city_id' => 'c1',
                'hours_text' => '10:00–20:00 '.self::CANARY,
                'district' => 'Северный',
            ]);
        }
    }

    private function prepareCitySnapshot(int $limit, string $revision, int $schemaVersion = 2): RecordSnapshot
    {
        return $this->asPublisherA(function () use ($limit, $revision, $schemaVersion): RecordSnapshot {
            return app(PreparePointSnapshot::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new CollectionKey(cityId: 'c1', limit: $limit, afterId: null, schemaVersion: $schemaVersion),
                $revision,
            );
        });
    }

    /**
     * @param array<string, array<string, int>> $revisions
     * @param array<string, array<string, mixed>> $snapshots
     * @param list<array<string, mixed>> $grants
     * @param list<array<string, mixed>> $activeExtensions
     */
    private function publishGeneration(
        ?int $baseGeneration,
        array $revisions,
        array $snapshots,
        string $opKey,
        array $grants = [],
        array $activeExtensions = [],
    ): \FlexCMS\Publication\Data\PublicationReceipt {
        return $this->asPublisherA(function () use ($baseGeneration, $revisions, $snapshots, $opKey, $grants, $activeExtensions) {
            $viewer = Viewer::authenticated($this->siteA);
            $cand = app(PreparePublication::class)->handle(
                $this->siteA,
                $viewer,
                new ChangeSet(
                    baseGeneration: $baseGeneration,
                    revisions: $revisions,
                    snapshots: $snapshots,
                    grants: $grants,
                    activeExtensions: $activeExtensions,
                    theme: 'agency',
                    release: 'b1',
                ),
            );

            return app(Publish::class)->handle(
                $this->siteA,
                $viewer,
                PublishInput::fromCandidate($cand, $opKey),
            );
        });
    }

    /** @param array<string, string> $server */
    private function dispatchPublicRequest(string $uri, string $host, array $server = []): Response
    {
        auth()->guard()->forgetUser();
        $request = Request::create("https://{$host}{$uri}", 'GET', server: $server);
        $outer = request();
        app()->instance('request', $request);

        try {
            return (clone app('router'))->dispatch($request);
        } finally {
            app()->instance('request', $outer);
        }
    }

    private function assertCleanCanary(string $raw): void
    {
        foreach ([
            self::CANARY,
            htmlspecialchars(self::CANARY),
            rawurlencode(self::CANARY),
            base64_encode(self::CANARY),
            trim((string) json_encode(self::CANARY, JSON_HEX_AMP | JSON_THROW_ON_ERROR), '"'),
        ] as $needle) {
            self::assertStringNotContainsString($needle, $raw);
        }
    }
}
