<?php

declare(strict_types=1);

namespace Tests\Acceptance\Journey;

use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\PreviousClient\Clients\NMinusOne;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 2).'/PreviousClient/Clients/NMinusOne.php';

final class PublishedPageJourneyTest extends PublicationTestCase
{
    public function test_published_page_through_previous_client(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snapshot = $this->seedPickupPointsAndPrepareSnapshot(24);
        $revs['main-menu'] = $revs['menu'];
        unset($revs['menu']);
        $this->publishPage(new ChangeSet(null, array_map(fn ($r) => ['ru' => $r], $revs), ['city' => $snapshot->toArray()]));
        $reader = new NMinusOne;
        $read = function (string $path, int $generation, int $count) use ($reader): void {
            auth()->forgetGuards();
            $response = $this->get("https://a.test/api/v1/page?path=/$path", ['If-None-Match' => '"old"']);
            $response->assertStatus(200)->assertJsonPath('generation', "g$generation");
            self::assertCount($count, $response->json('entities'));
            self::assertCount($count, array_filter($reader->read($response->json()), fn ($card) => $card['kind'] === 'point'));
        };
        $read('delivery', 1, 4);
        $read('promo', 1, 6);
        $weekly = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $read('promo', 1, 6);
        $this->publishPage(new ChangeSet(1, ['weekly' => ['ru' => $weekly->revision]]));
        // No outbox worker. Even conditional requests must see the committed head.
        for ($i = 0; $i < 100; $i++) {
            $read('delivery', 2, 4);
            $read('promo', 2, 8);
        }

        $snapshot = $this->asPublisherA(fn () => app(PreparePointSnapshot::class)->handle(
            $this->siteA, Viewer::authenticated($this->siteA), new CollectionKey('c1', 24, null, 2), 'r8',
        ));
        $sql = [];
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });
        foreach ([8, 1, 12, 24] as $index => $count) {
            $overrides = ['collection' => 'city'];
            if ($index > 0) {
                $overrides['limit'] = min($count, 12);
            }
            $blocks = [new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', $overrides)];
            if ($count === 24) {
                $blocks[] = new Placement('front-8', 'studio.pickup-points', 1, 'default', null, $overrides + ['afterId' => 'info12']);
            }
            $page = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
                null, 'delivery', ['title' => 'Выдача', 'index' => true], ['main' => new Slot('main', $blocks)],
            ), sharedSections: ['weekly' => ['limit' => 8]]);
            $this->publishPage(new ChangeSet(2 + $index, ['delivery' => ['ru' => $page->revision]], ['city' => $snapshot->toArray()]));
            $queries = 0;
            $read('delivery', 3 + $index, $count);
            $sql[$count] = $queries;
            $read('promo', 3 + $index, 8);
        }
        self::assertGreaterThan(0, $sql[1]);
        self::assertCount(1, array_unique($sql));
        $this->assertCleanScopeTickets();
        if ($dir = getenv('T18_EVIDENCE_DIR')) {
            file_put_contents("$dir/page-sql.json", json_encode($sql, JSON_THROW_ON_ERROR));
        }
    }

    private function publishPage(ChangeSet $change): void
    {
        $this->asPublisherA(function () use ($change): void {
            $viewer = Viewer::authenticated($this->siteA);
            $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer, $change);
            app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, 'journey-'.($change->baseGeneration ?? 0)));
        });
    }
}
