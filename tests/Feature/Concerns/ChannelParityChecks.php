<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Invocation\Data\InvocationMetadata;
use CoreX\Operations\Errors\Exceptions\ApiError;
use Dom\HTMLDocument;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\DraftPatch;
use Tests\Support\PointSelection;
use Tests\Support\PointTransport;

trait ChannelParityChecks
{
    public function testDifferentNames(): void
    {
        $this->register();
        $other = app(SiteUserProvider::class)->member($this->b, self::OTHER, 1);
        $this->staff(fn () => app(RoleAdministration::class)->assign($this->role, $other));
        $tickets = $this->localWrites();
        foreach (['s1' => [$this->a, 'a', $this->editor], 's2' => [$this->b, 'b', $other]] as $site => [$scope, $host, $editor]) {
            $dto = $this->local($scope, $this->facts['input']);
            $expected = $this->facts[$site];
            self::assertSame(['items'], array_keys((array) $dto));
            self::assertSame(['id', 'title', 'address'], array_keys($dto->items[0]));
            self::assertSame($expected, (array) $dto);
            $this->clean(serialize($dto));
            $html = $this->send($this->requestFor('cards?ids=info1', $host, null));
            self::assertSame(200, $html->getStatusCode());
            $doc = HTMLDocument::createFromString($html->getContent(), LIBXML_NOERROR, 'UTF-8');
            $article = $doc->querySelector('article');
            self::assertSame(1, $doc->querySelectorAll('article')->length);
            self::assertSame(['data-id'], $article->getAttributeNames());
            self::assertSame($expected['items'][0], ['id' => $article->getAttribute('data-id'),
                'title' => $article->querySelector('h3')->textContent, 'address' => $article->querySelector('address')->textContent]);
            foreach (['points', 'staff/points'] as $path) {
                $response = app(WorkAuthentication::class)->run($editor, fn () => $this->send($this->requestFor("$path?ids=info1", $host, $path === 'points' ? null : 'editor-client')));
                self::assertSame(200, $response->getStatusCode());
                $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
                self::assertInstanceOf(\stdClass::class, $body);
                self::assertIsArray($body->items);
                self::assertInstanceOf(\stdClass::class, $body->items[0]);
                self::assertSame($expected, json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            }
            fwrite(STDOUT, json_encode([$site, $dto, $article->textContent, $body], JSON_UNESCAPED_UNICODE)."\n");
        }
        self::assertSame($this->facts['s1'], $this->core($this->facts['input']));
        self::assertSame($tickets, $this->localWrites());
        $expectedSelections = [];
        foreach ([self::A, self::B, self::A] as $i => $siteId) {
            $row = [$siteId, 'g41', ['info1'], ['id', 'title', 'address']];
            array_push($expectedSelections, ...array_fill(0, $i === 2 ? 1 : 4, $row));
        }
        self::assertSame($expectedSelections, $this->source->selections);
        fwrite(STDOUT, ' projected='.count($this->source->selections).' closedReads='.$this->source->closedReads."\n");
        $this->changeEpoch();
    }

    public function testForbiddenField(): void
    {
        self::assertSame(['info1'], PointSelection::validated(['ids' => 'info1'])->ids);
        $this->rejected(fn () => PointSelection::validated(['ids' => 'info1', 'internal' => true]), 'invalid_input', 422);
        $this->register();
        $before = $this->state();
        $input = $this->deniedInput;
        $this->rejected(fn () => $this->local($this->a, $input), 'invalid_input', 422);
        $this->rejected(fn () => $this->core($input), 'invalid_input', 422);
        $this->rejected(fn () => $this->core(['ids' => 'info1'], ['siteId' => self::B]), 'invalid_input', 422);
        foreach (['points', 'cards', 'staff/points'] as $path) {
            $this->problem($this->requestFor($path.'?'.http_build_query($input)), 'invalid_input');
        }
        self::assertSame($before, $this->state());
        $this->changeEpoch();
    }

    public function testMissingClient(): void
    {
        $this->register();
        $request = $this->requestFor('staff/points?ids=info1', client: null);
        $before = $this->state();
        self::assertSame($this->editor, auth()->user());
        try {
            PointTransport::context($request, new InvocationMetadata('probe', 'v1', 'points.read', 'GET'));
            self::fail('Missing client reached handler');
        } catch (ApiError $error) {
            self::assertSame(['operations.authentication_required', 401], [$error->errorCode, $error->status]);
            $this->clean($error->getMessage());
        }
        self::assertSame($before, $this->state());
        $this->problem($request, 'authentication_required');
        $this->problem($this->requestFor('staff/points?ids=info1&client=editor-client', client: null), 'authentication_required');
        $this->problem($this->requestFor('staff/draft', client: null, patch: ['version' => 1, 'title' => 'Title']), 'authentication_required');
        $this->problem($this->requestFor('staff/points?ids=info1', client: 'other'), 'authentication_required');
        self::assertSame($before, $this->state());
        $response = $this->send($this->requestFor('points?ids=info1', client: null));
        self::assertSame($this->facts['s1'], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        $this->changeEpoch();
    }

    private function observedDraft(int $writer, array $expected): void
    {
        DB::purge('observer');
        config(['database.connections.observer' => config('database.connections.pgsql')]);
        $connection = DB::connection('observer');
        $pid = $connection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $pid);
        $row = $connection->table('sit_nodes')->where('id', self::NODE)->first(['title', 'version']);
        self::assertSame($expected, [$row->title, $row->version]);
        fwrite(STDOUT, " writer=$writer reader=$pid title=$row->title version=$row->version\n");
    }

    public function testStaleCommand(): void
    {
        $this->register();
        $input = ['version' => 1, 'title' => 'next'];
        $patch = DraftPatch::validated($input);
        self::assertSame($input, (array) $patch);
        $tickets = $this->localWrites();
        $writes = [];
        $levels = [];
        DB::listen(function (QueryExecuted $event) use (&$writes, &$levels, $tickets) {
            if ($event->connectionName === 'control' && str_starts_with($event->sql, 'insert into "corex_scope_tickets"')) {
                $levels[] = DB::transactionLevel();
            }
            if ($event->connectionName === 'pgsql' && str_starts_with($event->sql, 'update "sit_nodes"')) {
                $writer = $event->connection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
                $writes[] = $writer;
                self::assertGreaterThan(0, $event->connection->transactionLevel());
                self::assertSame([...$tickets, 'outstanding'], $this->localWrites());
                $dirty = $event->connection->table('sit_nodes')->where('id', self::NODE)->first(['title', 'version']);
                self::assertSame(['next', 2], [$dirty->title, $dirty->version]);
                $this->observedDraft($writer, ['draft-a', 1]);
            }
        });
        $saved = $this->send($this->requestFor('staff/draft', patch: $input));
        self::assertSame(200, $saved->getStatusCode(), $saved->getContent());
        self::assertSame(['version' => 2], json_decode($saved->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([1], $levels);
        self::assertCount(1, $writes);
        $this->observedDraft($writes[0], ['next', 2]);
        self::assertSame([...$tickets, 'committed'], $this->localWrites());
        $before = $this->state();
        try {
            $this->staff(fn () => $patch->apply($this->a, app(Viewer::class), self::NODE));
            self::fail('Local replay committed');
        } catch (Denied $error) {
            self::assertSame(['conflict', 409], [$error->getMessage(), $error->getCode()]);
        }
        $before['tickets'][] = 'rolled-back';
        self::assertSame($before, $this->state());
        $this->problem($this->requestFor('staff/draft', patch: ['title' => 'second tab'] + $input), 'conflict', true);
        self::assertCount(1, $writes);
        self::assertSame([1, 1, 1], $levels);
        $this->observedDraft($writes[0], ['next', 2]);
        self::assertSame($this->facts['s1'], (array) $this->local($this->a, $this->facts['input']));
        fwrite(STDOUT, ' updates='.count($writes).' replay=409 second-tab=409'."\n");
        $this->changeEpoch();
    }

    public function testScopeCleanup(): void
    {
        $this->register();
        $other = app(SiteUserProvider::class)->member($this->b, self::OTHER, 1);
        $this->staff(fn () => app(RoleAdministration::class)->assign($this->role, $other));
        auth()->guard()->forgetUser();
        $tickets = $this->localWrites();
        $frame = static fn () => [app(SiteScope::class)->siteId, app(Viewer::class)->kind()->value,
            auth()->user()?->principalId(), app()->bound('sites.data'), app()->getLocale()];
        $a = fn () => app(PublicExecution::class)->run($this->a, Viewer::guest(), PublicAction::Read,
            fn () => [$frame(), (array) $this->local($this->a, $this->facts['input'])]);
        $initial = $this->snapshot();
        $before = $a();
        self::assertSame([[self::A, 'guest', null, false, 'ru'], $this->facts['s1']], $before);
        $dirty = null;
        try {
            app(WorkAuthentication::class)->run($other, function () use ($frame, &$dirty) {
                app(SiteExecution::class)->run($this->b, Viewer::authenticated($this->b), function () use ($frame, &$dirty) {
                    $dirty = [$frame(), (array) $this->read->handle($this->b, app(Viewer::class), PointSelection::validated($this->facts['input']))];
                    throw new \DomainException('format_failed', 503);
                });
            });
            self::fail('Exception not propagated');
        } catch (\DomainException $error) {
            self::assertSame(['format_failed', 503], [$error->getMessage(), $error->getCode()]);
            $this->clean($error->getMessage());
        }
        self::assertSame([[self::B, 'staff', self::OTHER, true, 'en'], $this->facts['s2']], $dirty);
        self::assertNotSame($before, $dirty);
        self::assertNull(auth()->user());
        self::assertSame($initial, $this->snapshot());
        $this->problem($this->requestFor('staff/points?ids=info1'), 'authentication_required');
        $after = $a();
        self::assertSame($before, $after);
        self::assertSame($initial, $this->snapshot());
        self::assertSame($tickets, $this->localWrites());
        fwrite(STDOUT, json_encode([$before, $dirty, 'format_failed', $after], JSON_UNESCAPED_UNICODE)."\n");
        $this->changeEpoch();
    }
}
